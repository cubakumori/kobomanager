<?php

declare(strict_types=1);

require_once __DIR__ . '/HttpTestCase.php';

/**
 * CONTRATO de permisos por columna: ningún endpoint devuelve datos de un campo oculto.
 *
 * Los fallos de FieldScope encontrados en las revisiones eran siempre de la misma clase:
 * un endpoint (o una forma del dato: grupo repetido, adjunto, alias hoja, respuesta del
 * PUT) que se saltaba el recorte. En vez de un test por caso, este siembra un envío con
 * valores «canario» (prefijo ZZHIDDEN) en campos ocultos de todas las formas conocidas y
 * barre la API entera buscando el canario en CUALQUIER respuesta.
 *
 * El barrido lee la tabla de rutas de `api/index.php`, así que una ruta nueva queda
 * cubierta sin tocar este archivo. Lo que sí hay que mantener a mano:
 *   - QUERY_VARIANTS: parámetros con los que el cliente nombra un campo o busca;
 *   - seedScenario(): si aparece una forma nueva de guardar datos de un campo.
 */
final class FieldScopeContractHttpTest extends HttpTestCase
{
    /** Prefijo común de todos los canarios (se busca sin distinguir mayúsculas). */
    private const CANARY = 'zzhidden';
    /** Valor de un campo VISIBLE: prueba que el endpoint devolvió datos de verdad. */
    private const VISIBLE = 'VISIBLEOK';

    private const HIDDEN = ['secreto', 'datos/dni', 'datos/foto', 'hogar/telefono', 'estado_oculto'];

    /** Variantes de consulta por patrón de ruta (además de la petición sin parámetros). */
    private const QUERY_VARIANTS = [
        'forms/:id/submissions' => [
            'search=ZZHIDDENTOP', 'search=ZZHIDDENGRP', 'search=ZZHIDDENREP', 'search=zzhiddenopt',
            'sort=field:secreto_asc', 'sort=field:datos/dni_desc', 'sort=field:dni_asc',
            'per_page=100&admissible=1',
        ],
        'forms/:id/export' => [
            'format=csv', 'format=xlsx', 'format=csv&search=ZZHIDDENTOP', 'format=xlsx&review=pending',
        ],
        'forms/:id/scope-fields' => [
            'values=secreto', 'values=datos/dni', 'values=dni', 'values=hogar/telefono',
            'values=telefono', 'values=estado_oculto', 'values=hogar', 'values=datos',
        ],
        'forms/:id/stats' => ['status=all', 'status=all&group=1', 'status=pending'],
        'forms/:id/quality' => ['scope=all', 'scope=approved'],
        'forms/:id/quality/export' => ['format=csv', 'format=xlsx', 'scope=all'],
        'forms/:id/risk' => ['scope=all'],
        'forms/:id/sample' => ['denominator=all'],
        'forms/:id/comments' => ['search=ZZHIDDENTOP', 'status=pending'],
        'public/share/:token/submissions' => ['search=ZZHIDDENTOP', 'search=zzhiddenopt', 'per_page=100'],
    ];

    /** Endpoints que DEBEN responder 200 con el valor visible (el barrido no puede pasar en vacío). */
    private const MUST_SHOW_VISIBLE = [
        'forms/:id/submissions', 'forms/:id/export', 'submissions/:id',
        'public/share/:token/submissions', 'public/share/:token/submissions/:uid',
    ];

    /** Endpoints que deben responder 200 aunque no lleven el valor visible. */
    private const MUST_BE_OK = [
        'forms/:id/stats', 'forms/:id/map', 'forms/:id/scope-fields',
        'public/share/:token', 'public/share/:token/stats', 'public/share/:token/map',
    ];

    private int $formId;
    private string $token;
    private string $ticket;

    /** Formulario con esquema, un envío con canarios en campos ocultos, usuario restringido y enlace público. */
    private function seedScenario(array $formCols = []): void
    {
        $schema = [
            'languages' => [null], 'default_language' => null,
            'fields' => [
                'nombre'         => ['leaf' => 'nombre', 'type' => 'text', 'list' => null, 'multi' => false, 'label' => ['' => 'Nombre']],
                'region'         => ['leaf' => 'region', 'type' => 'select_one', 'list' => 'regiones', 'multi' => false, 'label' => ['' => 'Región']],
                'equipo'         => ['leaf' => 'equipo', 'type' => 'select_one', 'list' => 'equipos', 'multi' => false, 'label' => ['' => 'Equipo']],
                'encuestador'    => ['leaf' => 'encuestador', 'type' => 'text', 'list' => null, 'multi' => false, 'label' => ['' => 'Encuestador']],
                'secreto'        => ['leaf' => 'secreto', 'type' => 'text', 'list' => null, 'multi' => false, 'label' => ['' => 'ZZHIDDENLABEL-secreto']],
                'datos/dni'      => ['leaf' => 'dni', 'type' => 'text', 'list' => null, 'multi' => false, 'label' => ['' => 'ZZHIDDENLABEL-dni']],
                'datos/foto'     => ['leaf' => 'foto', 'type' => 'image', 'list' => null, 'multi' => false, 'label' => ['' => 'ZZHIDDENLABEL-foto']],
                'datos/edad'     => ['leaf' => 'edad', 'type' => 'integer', 'list' => null, 'multi' => false, 'label' => ['' => 'Edad']],
                'hogar/telefono' => ['leaf' => 'telefono', 'type' => 'text', 'list' => null, 'multi' => false, 'label' => ['' => 'ZZHIDDENLABEL-tel']],
                'hogar/parentesco' => ['leaf' => 'parentesco', 'type' => 'text', 'list' => null, 'multi' => false, 'label' => ['' => 'Parentesco']],
                'estado_oculto'  => ['leaf' => 'estado_oculto', 'type' => 'select_one', 'list' => 'lista_oculta', 'multi' => false, 'label' => ['' => 'ZZHIDDENLABEL-estado']],
            ],
            'choices' => [
                'regiones'     => ['norte' => ['' => 'Norte'], 'sur' => ['' => 'Sur']],
                'equipos'      => ['eq1' => ['' => 'Equipo 1'], 'eq2' => ['' => 'Equipo 2']],
                'lista_oculta' => ['zzhiddenopt' => ['' => 'ZZHIDDENCHOICE']],
            ],
            'meta' => [], 'meta_fields' => [],
        ];
        $accId = $this->seedAccount(self::koboBase());
        $this->formId = $this->seedForm($accId, null, json_encode($schema, JSON_UNESCAPED_UNICODE));
        $cols = array_merge(['stats_team_field' => 'equipo', 'stats_enumerator_field' => 'encuestador', 'sample_field' => 'region'], $formCols);
        DB::run(
            'UPDATE forms SET stats_team_field = ?, stats_enumerator_field = ?, sample_field = ? WHERE id = ?',
            [$cols['stats_team_field'], $cols['stats_enumerator_field'], $cols['sample_field'], $this->formId]
        );

        foreach ([['s1', 1, 'norte', 'eq1'], ['s2', 2, 'sur', 'eq2']] as [$uid, $id, $region, $equipo]) {
            $this->seedSubmission($this->formId, $uid, [
                '_id' => $id, '_uuid' => $uid,
                '_submission_time' => '2024-01-0' . $id . 'T10:00:00',
                'start' => '2024-01-0' . $id . 'T09:00:00.000Z', 'end' => '2024-01-0' . $id . 'T09:20:00.000Z',
                '_geolocation' => [18.47, -69.9],
                'nombre' => self::VISIBLE, 'region' => $region, 'equipo' => $equipo, 'encuestador' => 'enc' . $id,
                'secreto' => 'ZZHIDDENTOP',
                'datos/dni' => 'ZZHIDDENGRP', 'datos/edad' => '30',
                'datos/foto' => 'zzhiddenfile.jpg',
                'estado_oculto' => 'zzhiddenopt',
                'hogar' => [
                    ['hogar/telefono' => 'ZZHIDDENREP', 'hogar/parentesco' => 'hijo'],
                    ['hogar/telefono' => 'ZZHIDDENREP2', 'hogar/parentesco' => 'hija'],
                ],
                '_attachments' => [
                    ['uid' => 'atthidden', 'question_xpath' => 'datos/foto', 'filename' => 'u/zzhiddenfile.jpg',
                     'media_file_basename' => 'zzhiddenfile.jpg', 'mimetype' => 'image/jpeg',
                     'download_url' => self::koboBase() . '/zzhiddenurl.jpg'],
                ],
            ], '2024-01-0' . $id . ' 10:00:00');
        }

        // Una edición antigua (hecha por un admin) que tocó un campo oculto y uno visible.
        $adminId = $this->seedUser('admin', 'admin@test.local', 'Secret123!');
        DB::run(
            "INSERT INTO audit_log (user_id, form_id, submission_uid, action, detail) VALUES (?, ?, 's0', 'edit', ?)",
            [$adminId, $this->formId, json_encode([
                'before'  => ['datos/dni' => 'ZZHIDDENOLD', 'secreto' => 'ZZHIDDENOLD2', 'nombre' => 'antes'],
                'after'   => ['datos/dni' => 'ZZHIDDENGRP', 'secreto' => 'ZZHIDDENTOP', 'nombre' => self::VISIBLE],
                'new_uid' => 's1',
            ])]
        );

        $userId = $this->seedUser('viewer', 'v@test.local', 'Secret123!');
        $this->grant($userId, $this->formId, view: true, edit: true, validate: true,
            fieldFilter: ['hidden' => self::HIDDEN], settings: true, sample: true);

        // Enlace con TODO expuesto; los adjuntos exigen política del servidor + contraseña.
        $this->setSetting('share_attachments_policy', 'require_password');
        $adminJar = $this->login('admin@test.local', 'Secret123!');
        $res = $this->request('POST', 'admin/shares', [
            'password' => 'Enlace-Publico-77',
            'form_id' => $this->formId, 'expose_list' => true, 'expose_detail' => true, 'expose_map' => true,
            'expose_stats' => true, 'expose_attachments' => true, 'expose_review_summary' => true,
            'expose_sample' => true, 'field_filter' => ['hidden' => self::HIDDEN],
        ], $adminJar);
        $this->assertSame(201, $res['status'], 'creación de enlace falló: ' . $res['raw']);
        $this->token = $res['json']['data']['token'];
        @unlink($adminJar);
        $unlock = $this->request('POST', "public/share/{$this->token}/unlock", ['password' => 'Enlace-Publico-77'], tempnam(sys_get_temp_dir(), 'kmanon'));
        $this->assertSame(200, $unlock['status'], $unlock['raw']);
        $this->ticket = (string) $unlock['json']['data']['ticket'];
    }

    /** Patrones de la tabla de rutas de api/index.php. */
    private static function routePatterns(): array
    {
        $src = file_get_contents(dirname(__DIR__, 2) . '/index.php');
        self::assertSame(1, preg_match('/\$routes\s*=\s*\[(.*?)\n\];/s', $src, $m), 'no se encontró la tabla de rutas');
        preg_match_all("/^\s*'([^']*)'\s*=>\s*'[^']+\.php'/m", $m[1], $mm);
        self::assertGreaterThan(60, count($mm[1]), 'la tabla de rutas se leyó incompleta');
        return array_values(array_unique($mm[1]));
    }

    private function concretePath(string $pattern): string
    {
        $isPublic = str_starts_with($pattern, 'public/');
        $isSubmission = str_starts_with($pattern, 'submissions/');
        $path = strtr($pattern, [
            ':token' => $this->token,
            ':uid'   => 's1',
            ':attId' => 'atthidden',
            ':id'    => $isSubmission ? 's1' : (string) $this->formId,
        ]);
        return $isSubmission && !$isPublic ? $path . '?form=' . $this->formId : $path;
    }

    /** Cuerpo en claro: si la respuesta es un XLSX (zip), concatena sus entradas. */
    private function haystack(array $res): string
    {
        if (!str_starts_with($res['raw'], "PK")) {
            return $res['raw'];
        }
        $tmp = tempnam(sys_get_temp_dir(), 'kmx');
        file_put_contents($tmp, $res['raw']);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($tmp) === true, 'xlsx ilegible');
        $out = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $out .= $zip->getFromIndex($i);
        }
        $zip->close();
        @unlink($tmp);
        return $out;
    }

    private function assertNoCanary(array $res, string $what): string
    {
        $this->assertLessThan(500, $res['status'], "$what → error de servidor: " . substr($res['raw'], 0, 300));
        $hay = $this->haystack($res);
        $pos = stripos($hay, self::CANARY);
        $this->assertFalse(
            $pos,
            "$what devolvió datos de un campo oculto: …" . ($pos === false ? '' : substr($hay, max(0, $pos - 80), 200)) . '…'
        );
        return $hay;
    }

    /** Barre todas las rutas (GET) con sus variantes; devuelve [patrón => status de la petición base]. */
    private function sweep(?string $jar): array
    {
        $statuses = [];
        foreach (self::routePatterns() as $pattern) {
            $isPublic = str_starts_with($pattern, 'public/');
            $path = $this->concretePath($pattern);
            $sep  = str_contains($path, '?') ? '&' : '?';
            $variants = array_merge([''], self::QUERY_VARIANTS[$pattern] ?? []);
            foreach ($variants as $q) {
                $url = $q === '' ? $path : $path . $sep . str_replace(' ', '%20', $q);
                $res = $isPublic
                    ? $this->request('GET', $url, null, tempnam(sys_get_temp_dir(), 'kmanon'), ['X-Share-Ticket: ' . $this->ticket])
                    : $this->request('GET', $url, null, $jar);
                $hay = $this->assertNoCanary($res, "GET $url");
                if ($q === '') {
                    $statuses[$pattern] = $res['status'];
                    if (in_array($pattern, self::MUST_SHOW_VISIBLE, true)) {
                        $this->assertSame(200, $res['status'], "GET $url: " . substr($res['raw'], 0, 300));
                        $this->assertStringContainsString(self::VISIBLE, $hay, "GET $url no devolvió el campo visible");
                    }
                    if (in_array($pattern, self::MUST_BE_OK, true)) {
                        $this->assertSame(200, $res['status'], "GET $url: " . substr($res['raw'], 0, 300));
                    }
                } elseif (str_starts_with($q, 'search=')) {
                    // Buscar por el valor de un campo oculto no puede encontrar el envío.
                    $this->assertStringNotContainsString(self::VISIBLE, $hay, "GET $url encontró por un campo oculto");
                }
            }
        }
        return $statuses;
    }

    public function testCanaryIsDetectableWithoutRestriction(): void
    {
        // Control: sin recorte, el canario SÍ sale (si no, el barrido no probaría nada).
        $this->seedScenario();
        $jar = $this->login('admin@test.local', 'Secret123!');
        foreach (["forms/{$this->formId}/submissions", "forms/{$this->formId}/export?format=xlsx", "submissions/s1?form={$this->formId}"] as $path) {
            $res = $this->request('GET', $path, null, $jar);
            $this->assertSame(200, $res['status'], $path);
            $hay = $this->haystack($res);
            foreach (['ZZHIDDENTOP', 'ZZHIDDENGRP', 'ZZHIDDENREP'] as $c) {
                $this->assertStringContainsString($c, $hay, "$path debería mostrar $c al admin");
            }
        }
        @unlink($jar);
    }

    public function testNoGetEndpointLeaksHiddenFields(): void
    {
        $this->seedScenario();
        $jar = $this->login('v@test.local', 'Secret123!');
        $statuses = $this->sweep($jar);

        // El adjunto del campo oculto no se sirve, ni con sesión ni por el enlace.
        $this->assertNotSame(200, $statuses['submissions/:id/attachments/:attId']);
        $this->assertNotSame(200, $statuses['public/share/:token/submissions/:uid/attachments/:attId']);
        @unlink($jar);
    }

    public function testNoLeakWhenTeamEnumeratorAndSampleFieldsAreHidden(): void
    {
        // Los ejes configurados en el formulario (equipo, encuestador, muestra) apuntan
        // a campos ocultos para este usuario: sus valores tampoco pueden salir agregados.
        $this->seedScenario([
            'stats_team_field' => 'estado_oculto', 'stats_enumerator_field' => 'secreto', 'sample_field' => 'estado_oculto',
        ]);
        $jar = $this->login('v@test.local', 'Secret123!');
        $this->sweep($jar);
        @unlink($jar);
    }

    public function testWriteEndpointsDoNotLeakHiddenFields(): void
    {
        $this->seedScenario();
        $jar = $this->login('v@test.local', 'Secret123!');
        $f = $this->formId;

        $calls = [
            ['POST', "submissions/s2/review?form=$f", ['status' => 'approved', 'note' => 'ok']],
            ['POST', "forms/$f/review", ['uids' => ['s2'], 'status' => 'on_hold', 'note' => 'ok']],
            ['POST', "forms/$f/quality/suggest", []],
            ['PUT',  "forms/$f/favorite", ['favorite' => true]],
            // Intentos de escribir/leer un campo oculto a través de la edición.
            ['PUT',  "submissions/s2?form=$f", ['data' => ['secreto' => 'x']]],
            ['PUT',  "submissions/s2?form=$f", ['data' => ['datos/dni' => 'x']]],
            // Edición legítima: va la última porque cambia el uid del envío.
            ['PUT',  "submissions/s1?form=$f", ['data' => ['nombre' => 'VISIBLEOK2']]],
        ];
        foreach ($calls as [$method, $path, $body]) {
            $res = $this->request($method, $path, $body, $jar);
            $this->assertNoCanary($res, "$method $path");
        }
        // La edición legítima funcionó (si no, su respuesta no probaría nada).
        $this->assertSame(200, $res['status'], $res['raw']);
        $this->assertStringContainsString('VISIBLEOK2', $res['raw']);
        @unlink($jar);
    }
}
