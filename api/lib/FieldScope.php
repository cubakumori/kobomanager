<?php
/**
 * Permisos a nivel de columna: oculta CIERTOS campos de un formulario a un viewer
 * (o a un enlace compartido), recortándolos de toda salida de lectura.
 *
 * Gemelo de RowScope: mientras RowScope decide QUÉ filas (envíos) se ven —filtrando
 * sobre el payload completo—, FieldScope decide QUÉ campos salen, recortando claves
 * del payload DESPUÉS de aplicar el scoping. Son ortogonales y componen sin conflicto
 * (p. ej. «filtra por región pero no muestres la columna región» funciona solo).
 *
 * Forma del filtro (denylist): { "hidden": [...], "readonly": [...] }
 *   - `hidden`   → el campo NO se ve (se recorta de toda lectura).
 *   - `readonly` → el campo SE VE pero NO se puede editar (tercer estado; solo
 *     tiene efecto en usuarios con can_edit — los enlaces compartidos ya son de
 *     solo lectura y no lo usan). Un campo oculto nunca está además en readonly.
 *   - NULL / sin claves  → sin restricción. Retrocompatible: una lista pelada o
 *     un objeto sin `readonly` siguen significando «ocultas».
 *   - cada clave es la ruta tal como aparece en el JSON del envío y en `scope-fields`
 *     (hoja `region` o ruta de grupo `g_a/region`).
 *
 * Se guarda en `user_form_permissions.field_filter` (por usuario+formulario) y en
 * `share_links.field_filter` (por enlace). Los administradores no tienen restricción.
 */
class FieldScope {

    /**
     * Regla normalizada del usuario para un formulario, o null si no oculta nada.
     * Admin → null (bypass). Viewer sin fila o con field_filter vacío → null.
     */
    public static function ruleForUser(array $user, int $formId): ?array {
        if (($user['role'] ?? '') === 'admin') {
            return null;
        }
        $row = Auth::permissionRow((int) $user['id'], $formId); // fila cacheada por petición
        if (!$row || $row['field_filter'] === null || $row['field_filter'] === '') {
            return null;
        }
        return self::normalize(json_decode((string) $row['field_filter'], true));
    }

    /** Regla de ocultado de columnas de un enlace compartido (canónica) o null. */
    public static function ruleForLink(array $link): ?array {
        return self::normalize(
            ($link['field_filter'] ?? null) ? json_decode((string) $link['field_filter'], true) : null
        );
    }

    /**
     * Normaliza un filtro crudo (de BD o enviado por el admin) a
     * `{hidden:[...], readonly:[...]}`, o null si no restringe nada. Acepta
     * `{hidden, readonly}`, `{hidden}` o una lista pelada (= ocultas).
     */
    public static function normalize($raw): ?array {
        if (is_array($raw) && array_is_list($raw)) {
            $raw = ['hidden' => $raw];
        }
        if (!is_array($raw)) {
            return null;
        }
        // Nunca se restringen metadatos de Kobo (`_*`): no son columnas de datos y
        // varios (adjuntos, geo) se gestionan aparte en apply().
        $clean = function ($list): array {
            if (!is_array($list)) return [];
            $out = [];
            foreach ($list as $k) {
                $k = trim((string) $k);
                if ($k === '' || str_starts_with($k, '_')) continue;
                $out[$k] = true;
            }
            return array_keys($out);
        };
        $hidden   = $clean($raw['hidden'] ?? null);
        // Oculto gana a solo-lectura: una clave no puede estar en ambos.
        $readonly = array_values(array_diff($clean($raw['readonly'] ?? null), $hidden));
        if (!$hidden && !$readonly) {
            return null;
        }
        return ['hidden' => $hidden, 'readonly' => $readonly];
    }

    /** Lista de claves ocultas (o [] si no hay restricción). */
    public static function hidden(?array $rule): array {
        return $rule['hidden'] ?? [];
    }

    /**
     * Forma canónica de una clave venida de fuera (filtro, `?values=`, xpath de un
     * adjunto) para compararla con la denylist:
     *   - sin `\` ni `"`: RowScope::jsonPath() los descarta al construir la ruta
     *     JSON, así que `re"gion` consultaría `region`; la comprobación debe ver la
     *     MISMA clave que acabará consultándose;
     *   - sin índices de repetición: Kobo da el xpath de un adjunto dentro de un
     *     grupo repetido como `grupo[2]/foto`, y el esquema lo llama `grupo/foto`.
     */
    public static function canonicalKey(string $key): string {
        $key = str_replace(['\\', '"'], '', $key);
        return (string) preg_replace('/\[\d+\]/', '', $key);
    }

    /** ¿La clave `$key` está oculta para esta regla? (compara su forma canónica) */
    public static function isHidden(?array $rule, string $key): bool {
        if ($rule === null) {
            return false;
        }
        return in_array($key, $rule['hidden'], true)
            || in_array(self::canonicalKey($key), $rule['hidden'], true);
    }

    /**
     * ¿`$key` es un CONTENEDOR (grupo o grupo repetido) con algún campo oculto dentro?
     * Un grupo repetido se guarda como UN valor JSON bajo la clave del grupo, así que
     * consultar esa clave en bruto (valores distintos, filtro) devolvería también a sus
     * hijos ocultos. `apply()` sí baja y recorta; quien lea la clave directamente de la
     * BD debe rechazarla con esto.
     */
    public static function containsHidden(?array $rule, string $key): bool {
        if ($rule === null) {
            return false;
        }
        $prefix = self::canonicalKey($key) . '/';
        foreach ($rule['hidden'] as $h) {
            if (str_starts_with(self::canonicalKey((string) $h), $prefix)) {
                return true;
            }
        }
        return false;
    }

    /** Lista de claves de solo lectura (o [] si no hay restricción). */
    public static function readonlyFields(?array $rule): array {
        return $rule['readonly'] ?? [];
    }

    /** ¿La clave `$key` es de solo lectura (visible pero no editable)? */
    public static function isReadonly(?array $rule, string $key): bool {
        if ($rule === null) {
            return false;
        }
        $ro = $rule['readonly'] ?? [];
        return in_array($key, $ro, true) || in_array(self::canonicalKey($key), $ro, true);
    }

    /**
     * Rutas de campos de datos VISIBLES del esquema (las del esquema, no `_*`, menos
     * las ocultas). Las usa la búsqueda restringida (SubmissionSearch::clauseVisible).
     */
    public static function visiblePaths(?array $rule, ?array $schema): array {
        $hidden = array_flip(self::hidden($rule));
        $paths  = [];
        foreach (array_keys($schema['fields'] ?? []) as $k) {
            $k = (string) $k;
            if (str_starts_with($k, '_') || isset($hidden[$k])) continue;
            $paths[] = $k;
        }
        return $paths;
    }

    /**
     * Recorta el esquema RESUELTO (de FormSchema::resolve: {labels, options, multi})
     * quitando las claves ocultas. Evita filtrar incluso la ETIQUETA de un campo
     * oculto (que puede ser sensible, p. ej. «Estado serológico»). Null → sin cambios.
     */
    public static function applySchema(?array $rule, array $resolved): array {
        if ($rule === null) {
            return $resolved;
        }
        $hidden = array_flip($rule['hidden']);
        // FormSchema::resolve registra cada campo también bajo su nombre HOJA
        // (`g_a/region` → `region`). Ese alias se retira junto con la ruta completa,
        // salvo que otro campo agrupado VISIBLE comparta la hoja (`g_b/region`):
        // entonces el alias sigue siendo válido para él.
        $allKeys = ($resolved['labels'] ?? []) + ($resolved['options'] ?? []) + array_flip($resolved['multi'] ?? []);
        $visibleLeaves = [];
        foreach (array_keys($allKeys) as $key) {
            $key   = (string) $key;
            $slash = strrpos($key, '/');
            if ($slash !== false && !isset($hidden[$key])) {
                $visibleLeaves[substr($key, $slash + 1)] = true;
            }
        }
        foreach (array_keys($hidden) as $key) {
            $key   = (string) $key;
            $slash = strrpos($key, '/');
            if ($slash === false) continue;
            $leaf = substr($key, $slash + 1);
            if (!isset($visibleLeaves[$leaf])) {
                $hidden[$leaf] = true;
            }
        }
        foreach (['labels', 'options'] as $k) {
            if (isset($resolved[$k]) && is_array($resolved[$k])) {
                $resolved[$k] = array_diff_key($resolved[$k], $hidden);
            }
        }
        if (isset($resolved['multi']) && is_array($resolved['multi'])) {
            $resolved['multi'] = array_values(array_filter(
                $resolved['multi'],
                fn($p) => !isset($hidden[$p])
            ));
        }
        return $resolved;
    }

    /**
     * Aplica el ocultado a un payload ya decodificado y lo devuelve LIMPIO:
     *   1) quita cada clave de datos oculta,
     *   2) filtra `_attachments` para descartar los adjuntos de campos ocultos,
     *   3) si algún campo geográfico está oculto, quita `_geolocation` (que duplica
     *      el geopoint principal) para que la ubicación no se filtre por el respaldo.
     * Con regla null devuelve el payload sin tocar. Punto único de verdad: cualquier
     * lectura para un usuario/enlace restringido pasa por aquí antes de calcular
     * derived/geo/adjuntos o de devolver `data`.
     */
    public static function apply(?array $rule, array $payload, ?array $schema = null): array {
        if ($rule === null) {
            return $payload;
        }
        $hidden    = $rule['hidden'];
        $hiddenMap = array_flip($hidden);
        $payload   = self::strip($payload, $hiddenMap);

        // Adjuntos de campos ocultos: fuera (el proxy/galería no debe exponerlos).
        // El xpath de un adjunto en un grupo repetido lleva índice (`grupo[2]/foto`):
        // se compara su forma canónica.
        if (isset($payload['_attachments']) && is_array($payload['_attachments'])) {
            $payload['_attachments'] = array_values(array_filter(
                $payload['_attachments'],
                function ($a) use ($hiddenMap) {
                    $field = is_array($a) ? ($a['question_xpath'] ?? null) : null;
                    return $field === null
                        || (!isset($hiddenMap[(string) $field])
                            && !isset($hiddenMap[self::canonicalKey((string) $field)]));
                }
            ));
        }

        // Geolocalización: si se oculta un campo geo del esquema, también el respaldo
        // `_geolocation` (Kobo lo deriva del geopoint principal y filtraría la posición).
        if ($schema !== null && array_intersect($hidden, Geo::geoFieldPaths($schema))) {
            unset($payload['_geolocation']);
        }

        return $payload;
    }

    /**
     * Quita las claves ocultas de un nivel del payload y baja a los GRUPOS REPETIDOS:
     * Kobo entrega un `begin_repeat` como lista de objetos bajo la clave del grupo,
     * y dentro cada respuesta lleva su ruta completa (`grupo/pregunta`; los repeats
     * anidados, otra lista dentro). Sin bajar, un campo oculto de un repeat seguiría
     * saliendo. Los metadatos `_*` (adjuntos, notas, geolocalización) no se recorren.
     */
    private static function strip(array $node, array $hiddenMap): array {
        foreach ($node as $k => $v) {
            $k = (string) $k;
            if (isset($hiddenMap[$k])) {
                unset($node[$k]);
                continue;
            }
            if (is_array($v) && $v !== [] && array_is_list($v) && !str_starts_with($k, '_')) {
                foreach ($v as $i => $item) {
                    if (is_array($item) && !array_is_list($item)) {
                        $node[$k][$i] = self::strip($item, $hiddenMap);
                    }
                }
            }
        }
        return $node;
    }
}
