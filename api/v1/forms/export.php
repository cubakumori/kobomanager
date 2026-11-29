<?php
/**
 * GET /api/v1/forms/{id}/export   (requiere can_view)
 * Exporta los envíos del formulario. Formato según `?format=` (csv por defecto o
 * xlsx). Respeta el scoping por filas y los mismos filtros que la lista (search,
 * review y el filtro avanzado `filter`): exporta exactamente lo que la tabla
 * muestra. No usa el envoltorio JSON: emite el archivo directamente como descarga.
 *
 *   - csv  → UTF-8 con BOM. Estándar (separador «,»); en Excel con configuración
 *            regional que espera «;» puede no separar en columnas → usar xlsx.
 *   - xlsx → hoja de cálculo nativa (columnas reales, sin ambigüedad de separador),
 *            vía lib/XlsxWriter (sin dependencias externas).
 *
 * Columnas: submitted_at + estado de revisión + un campo por pregunta + las
 * calculadas. Cabeceras y valores siguen el modo de etiquetas global (labels|raw);
 * en modo labels, las opciones (select_one/select_multiple) se muestran con su texto.
 */

$user   = Auth::require();
$formId = (int) Request::param('id');

if (Request::method() !== 'GET') {
    ErrorResponse::send('VALIDATION_ERROR', 'Método no permitido', 405);
}

$form = DB::run('SELECT id, name, schema_json FROM forms WHERE id = ? AND active = 1', [$formId])->fetch();
if (!$form) {
    ErrorResponse::send('NOT_FOUND', 'Formulario no encontrado');
}
Auth::requireForm($user, $formId, 'view');

$scope               = RowScope::ruleForUser($user, $formId);
[$scopeSql, $scopeP] = RowScope::sqlCondition($scope, 'sc.json_payload');

// Permisos por columna: campos ocultos a este usuario (no salen al CSV).
$schemaRaw  = $form['schema_json'] ? json_decode($form['schema_json'], true) : null;
$fieldScope = FieldScope::ruleForUser($user, $formId);

$search = trim((string) ($_GET['search'] ?? ''));
$review = (string) ($_GET['review'] ?? '');
$format = strtolower((string) ($_GET['format'] ?? 'csv'));
if (!in_array($format, ['csv', 'xlsx'], true)) $format = 'csv';

// Filtro avanzado del usuario: mismas reglas que en la lista (solo restringe; campos
// ocultos vetados).
$advFilter = null;
$rawFilter = trim((string) ($_GET['filter'] ?? ''));
if ($rawFilter !== '') {
    $advFilter = RowScope::normalize(json_decode($rawFilter, true));
    foreach (RowScope::fields($advFilter) as $f) {
        if (FieldScope::isHidden($fieldScope, $f) || FieldScope::containsHidden($fieldScope, $f)) {
            ErrorResponse::send('VALIDATION_ERROR', "El filtro usa un campo no disponible: $f");
        }
    }
}
[$advSql, $advP] = RowScope::sqlCondition($advFilter, 'sc.json_payload');

$where  = 'WHERE sc.form_id = ? AND ' . $scopeSql . ' AND ' . $advSql;
$params = array_merge([$formId], $scopeP, $advP);
if ($search !== '') {
    [$searchSql, $searchParams] = $fieldScope !== null
        ? SubmissionSearch::clauseVisible('sc', $search, FieldScope::visiblePaths($fieldScope, $schemaRaw))
        : SubmissionSearch::clause('sc', $search);
    $where  .= ' AND ' . $searchSql;
    $params  = array_merge($params, $searchParams);
}
if (in_array($review, ValidationStatus::STATUSES, true)) {
    // Estado vigente desnormalizado; mismos cuatro estados que la lista (antes
    // faltaba on_hold y el filtro se ignoraba en silencio al exportar).
    $where    .= ' AND sc.review_status = ?';
    $params[]  = $review;
}

// Consulta del export, en DOS pasadas SIN búfer (DB::stream): descubrimiento de
// columnas extra y emisión. La memoria queda en O(1 fila) aunque el formulario
// tenga cientos de miles de envíos (antes: fetchAll + doble json_decode en RAM).
$exportSql = "SELECT sc.json_payload, sc.submitted_at, sc.review_status
     FROM submissions_cache sc
     $where
     ORDER BY sc.submitted_at DESC, sc.id DESC";

// Esquema resuelto al idioma del usuario (etiquetas y opciones legibles).
$resolved  = FormSchema::resolve($schemaRaw, $user['locale']);
$labelsOn  = Settings::labelMode() === 'labels' && $resolved;
$labels    = $resolved['labels'] ?? [];
$options   = $resolved['options'] ?? [];
$multi     = array_flip($resolved['multi'] ?? []);

$leaf = static fn(string $k): string => (($p = strrpos($k, '/')) === false) ? $k : substr($k, $p + 1);

// Columnas de datos: orden del esquema primero, luego cualquier clave extra vista
// en los envíos (sin metadatos de Kobo, que empiezan por «_»). Primera pasada en
// streaming: solo acumula NOMBRES de columna, nunca las filas.
$columns = [];
foreach (array_keys($schemaRaw['fields'] ?? []) as $k) {
    if (!str_starts_with($k, '_') && !FieldScope::isHidden($fieldScope, (string) $k)) $columns[$k] = true;
}
foreach (DB::stream($exportSql, $params) as $r) {
    foreach (json_decode($r['json_payload'], true) ?: [] as $k => $_v) {
        if (!str_starts_with((string) $k, '_') && !FieldScope::isHidden($fieldScope, (string) $k)) $columns[$k] = true;
    }
}
$columns = array_keys($columns);

// Cabecera de una columna de datos (etiqueta o clave cruda).
$header = static function (string $k) use ($labelsOn, $labels, $leaf): string {
    if (!$labelsOn) return $k;
    return $labels[$k] ?? $labels[$leaf($k)] ?? $k;
};

// Valor mostrable de una celda (mapea códigos de opción a su etiqueta).
$cell = static function (string $k, $v) use ($labelsOn, $options, $multi, $leaf): string {
    $raw = (!is_scalar($v) && $v !== null) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string) ($v ?? '');
    if (!$labelsOn) return $raw;
    $opt = $options[$k] ?? $options[$leaf($k)] ?? null;
    if (!$opt) return $raw;
    if (isset($multi[$k]) || isset($multi[$leaf($k)])) {
        $codes = preg_split('/\s+/', trim((string) ($v ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return $codes ? implode(', ', array_map(fn($c) => $opt[$c] ?? $c, $codes)) : $raw;
    }
    $code = (string) ($v ?? '');
    return array_key_exists($code, $opt) ? $opt[$code] : $raw;
};

// Neutraliza la inyección de fórmulas CSV: una celda cuyo primer carácter sea uno
// de = + - @ TAB CR es interpretada como fórmula por Excel/LibreOffice. Los datos
// vienen de envíos rellenados por terceros, así que se prefija un apóstrofo (fuerza
// texto) sin alterar el valor mostrado.
$csvSafe = static function ($v): string {
    $s = (string) $v;
    return ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) ? "'" . $s : $s;
};

// Cabeceras de las dos columnas de metadatos, en el idioma del usuario.
$metaHeaders = $user['locale'] === 'en'
    ? ['submitted' => 'Submitted', 'review' => 'Review']
    : ['submitted' => 'Enviado', 'review' => 'Revisión'];
$reviewWords = $user['locale'] === 'en'
    ? ['pending' => 'Pending', 'approved' => 'Approved', 'on_hold' => 'On hold', 'rejected' => 'Rejected']
    : ['pending' => 'Pendiente', 'approved' => 'Aprobado', 'on_hold' => 'En espera', 'rejected' => 'Rechazado'];

// Columnas calculadas (las mismas que la tabla): se computan con lib/Derived,
// idéntico al detalle y la lista. Van al final, tras las columnas de datos.
$derivedHeaders = $user['locale'] === 'en'
    ? ['Duration (s)', 'Has attachments', 'Has geo']
    : ['Duración (s)', 'Tiene adjuntos', 'Tiene geo'];
$yesNo = $user['locale'] === 'en' ? ['yes' => 'Yes', 'no' => 'No'] : ['yes' => 'Sí', 'no' => 'No'];

// Fila de cabecera, común a ambos formatos.
$headerRow = array_merge(
    [$metaHeaders['submitted'], $metaHeaders['review']],
    array_map($header, $columns),
    $derivedHeaders
);

$safeName = preg_replace('/[^A-Za-z0-9_-]+/', '_', $form['name']) ?: 'export';

// Construye la fila de datos de un envío (valores mostrables). La duración se
// devuelve como int|'' para que en xlsx sea una celda numérica de verdad; en CSV
// da igual (todo es texto). Recorta los campos ocultos: adjuntos/geo de un campo
// oculto no cuentan en las columnas calculadas.
$dataRow = static function (array $r) use ($fieldScope, $schemaRaw, $columns, $cell, $reviewWords, $yesNo): array {
    $data = FieldScope::apply($fieldScope, json_decode($r['json_payload'], true) ?: [], $schemaRaw);
    $line = [$r['submitted_at'], $reviewWords[$r['review_status']] ?? $r['review_status']];
    foreach ($columns as $k) {
        $line[] = $cell($k, $data[$k] ?? null);
    }
    $d = Derived::compute($data, $schemaRaw, $r['submitted_at']);
    $line[] = $d['duration_s'] ?? '';
    $line[] = $d['has_attachments'] ? $yesNo['yes'] : $yesNo['no'];
    $line[] = $d['has_geo'] ? $yesNo['yes'] : $yesNo['no'];
    return $line;
};

if ($format === 'xlsx') {
    // --- Emitir XLSX (columnas nativas; sin ambigüedad de separador) ---
    require_once __DIR__ . '/../../lib/XlsxWriter.php';
    try {
        $xlsx = new XlsxWriter();
    } catch (Throwable $e) {
        ErrorResponse::send('INTERNAL_ERROR', 'No se pudo generar el archivo Excel');
    }
    $xlsx->addRow($headerRow);
    foreach (DB::stream($exportSql, $params) as $r) {
        $line = $dataRow($r);
        // La penúltima-1 columna (duración) es numérica: int si tiene valor.
        $dur = $line[count($line) - 3];
        $line[count($line) - 3] = ($dur === '' || $dur === null) ? '' : (int) $dur;
        $xlsx->addRow($line);
    }
    $xlsx->stream($safeName . '_' . date('Ymd') . '.xlsx');
    exit;
}

// --- Emitir CSV ---
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: ' . Attachments::contentDisposition('attachment', $safeName . '_' . date('Ymd') . '.csv'));

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF"); // BOM UTF-8 para Excel

// $escape = '' → CSV estándar (comillas dobladas, sin escape con barra). Además, en
// PHP 8.4+ el parámetro $escape debe pasarse explícitamente (su omisión está obsoleta).
fputcsv($out, array_map($csvSafe, $headerRow), ',', '"', '');
// Segunda pasada en streaming: decodificar UNA vez por fila y emitir directamente.
foreach (DB::stream($exportSql, $params) as $r) {
    fputcsv($out, array_map($csvSafe, $dataRow($r)), ',', '"', '');
}
fclose($out);
exit;
