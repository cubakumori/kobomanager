<?php

declare(strict_types=1);

require_once __DIR__ . '/HttpTestCase.php';

/**
 * Integración HTTP: lectura de envíos con permisos, scoping por filas (RowScope) y
 * ocultado por columna (FieldScope), más la exportación CSV.
 */
final class SubmissionsHttpTest extends HttpTestCase
{
    public function testListReturnsSeededSubmissions(): void
    {
        $this->seedUser('admin', 'admin@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId);
        $this->seedSubmission($formId, 'u1', ['_id' => 1, 'name' => 'Ana']);
        $this->seedSubmission($formId, 'u2', ['_id' => 2, 'name' => 'Beto']);
        $jar = $this->login('admin@test.local', 'Secret123!');

        $res = $this->request('GET', "forms/$formId/submissions", null, $jar);
        $this->assertSame(200, $res['status']);
        $this->assertSame(2, $res['json']['data']['total']);
        @unlink($jar);
    }

    public function testRowScopeLimitsListAndDetail(): void
    {
        $uid = $this->seedUser('viewer', 'v@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId);
        $this->seedSubmission($formId, 'in', ['_id' => 1, 'prov' => '1']);
        $this->seedSubmission($formId, 'out', ['_id' => 2, 'prov' => '2']);
        $this->grant($uid, $formId, view: true,
            rowFilter: ['conditions' => [['field' => 'prov', 'values' => ['1']]]]);
        $jar = $this->login('v@test.local', 'Secret123!');

        // La lista solo cuenta el envío en alcance.
        $list = $this->request('GET', "forms/$formId/submissions", null, $jar);
        $this->assertSame(1, $list['json']['data']['total']);

        // El detalle del envío fuera de alcance es 404; el de dentro, 200.
        $this->assertSame(200, $this->request('GET', 'submissions/in', null, $jar)['status']);
        $this->assertSame(404, $this->request('GET', 'submissions/out', null, $jar)['status']);
        @unlink($jar);
    }

    public function testSameUidInTwoFormsIsDisambiguatedByFormHint(): void
    {
        // Desde 1.52.0 el uid es único POR formulario: el mismo uid puede vivir en dos
        // formularios. Sin pista, el endpoint toma la primera fila (aquí, la del
        // formulario al que el viewer NO tiene acceso → 403); con `?form=` acierta.
        $uid = $this->seedUser('viewer', 'v@test.local', 'Secret123!');
        $accId = $this->seedAccount();
        $formA = $this->seedForm($accId);
        $formB = $this->seedForm($accId);
        $this->seedSubmission($formA, 'dup', ['_id' => 1, 'name' => 'A']);
        $this->seedSubmission($formB, 'dup', ['_id' => 2, 'name' => 'B']);
        $this->grant($uid, $formB, view: true, validate: true);
        $jar = $this->login('v@test.local', 'Secret123!');

        $this->assertSame(403, $this->request('GET', 'submissions/dup', null, $jar)['status']);
        $res = $this->request('GET', "submissions/dup?form=$formB", null, $jar);
        $this->assertSame(200, $res['status'], $res['raw']);
        $this->assertSame('B', $res['json']['data']['data']['name']);
        $this->assertSame($formB, $res['json']['data']['form']['id']);

        // La revisión con pista escribe en el formulario correcto (y solo en él).
        $res = $this->request('POST', "submissions/dup/review?form=$formB", ['status' => 'approved'], $jar);
        $this->assertSame(201, $res['status'], $res['raw']);
        $this->assertSame('approved', DB::run('SELECT review_status FROM submissions_cache WHERE form_id = ?', [$formB])->fetch()['review_status']);
        $this->assertSame('pending', DB::run('SELECT review_status FROM submissions_cache WHERE form_id = ?', [$formA])->fetch()['review_status']);
        @unlink($jar);
    }

    public function testFieldScopeHidesColumnInListAndDetail(): void
    {
        $uid = $this->seedUser('viewer', 'v@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId);
        $this->seedSubmission($formId, 'u1', ['_id' => 1, 'name' => 'Ana', 'secret' => 'TOPSECRET']);
        $this->grant($uid, $formId, view: true, fieldFilter: ['hidden' => ['secret']]);
        $jar = $this->login('v@test.local', 'Secret123!');

        // El detalle no incluye el campo oculto en `data`.
        $detail = $this->request('GET', 'submissions/u1', null, $jar);
        $this->assertSame(200, $detail['status']);
        $this->assertArrayHasKey('name', $detail['json']['data']['data']);
        $this->assertArrayNotHasKey('secret', $detail['json']['data']['data']);

        // La lista tampoco lo expone.
        $list = $this->request('GET', "forms/$formId/submissions", null, $jar);
        $this->assertArrayNotHasKey('secret', $list['json']['data']['items'][0]['data']);
        @unlink($jar);
    }

    public function testReadonlyFieldStaysVisibleAndIsFlagged(): void
    {
        $uid = $this->seedUser('viewer', 'v@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId);
        $this->seedSubmission($formId, 'r1', ['_id' => 1, 'name' => 'Ana', 'dni' => '123']);
        $this->grant($uid, $formId, view: true, edit: true, fieldFilter: ['readonly' => ['dni']]);
        $jar = $this->login('v@test.local', 'Secret123!');

        // Solo lectura ≠ oculto: el campo SÍ aparece en data y el detalle lo declara.
        $detail = $this->request('GET', 'submissions/r1', null, $jar);
        $this->assertSame(200, $detail['status']);
        $this->assertSame('123', $detail['json']['data']['data']['dni']);
        $this->assertSame(['dni'], $detail['json']['data']['readonly_fields']);
        @unlink($jar);
    }

    public function testStatsExcludeHiddenQuestionAndItsAttachments(): void
    {
        $uid = $this->seedUser('viewer', 'v@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $schema = json_encode(['fields' => [
            'estado' => ['type' => 'select_one yesno', 'leaf' => 'estado'],
            'region' => ['type' => 'select_one r', 'leaf' => 'region'],
        ]]);
        $formId = $this->seedForm($accId, null, $schema);
        $this->seedSubmission($formId, 's1', [
            '_id' => 1, 'estado' => 'si', 'region' => 'norte',
            '_attachments' => [['uid' => 'a1', 'question_xpath' => 'estado', 'media_file_basename' => 'x.jpg', 'mimetype' => 'image/jpeg', 'download_url' => 'http://x/a1']],
        ]);
        $this->seedSubmission($formId, 's2', ['_id' => 2, 'estado' => 'no', 'region' => 'sur']);
        $this->grant($uid, $formId, view: true, fieldFilter: ['hidden' => ['estado']]);
        $jar = $this->login('v@test.local', 'Secret123!');

        // status=all: el test cubre el ocultado de campos, no el alcance por defecto
        // (que de fábrica es «approved» y estos envíos no están revisados).
        $res = $this->request('GET', "forms/$formId/stats?status=all", null, $jar);
        $this->assertSame(200, $res['status']);
        $fieldsInStats = array_column($res['json']['data']['by_question'], 'field');
        // La pregunta oculta no aparece en los agregados; la visible sí.
        $this->assertNotContains('estado', $fieldsInStats);
        $this->assertContains('region', $fieldsInStats);
        // El adjunto del campo oculto tampoco cuenta.
        $this->assertSame(0, $res['json']['data']['attachments']['with']);
        @unlink($jar);
    }

    public function testAdvancedFilterRestrictsListAndCannotEscapeRowScope(): void
    {
        $uid = $this->seedUser('viewer', 'v@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId);
        $this->seedSubmission($formId, 'f1', ['_id' => 1, 'region' => 'norte', 'estado' => 'ok']);
        $this->seedSubmission($formId, 'f2', ['_id' => 2, 'region' => 'norte', 'estado' => 'mal']);
        $this->seedSubmission($formId, 'f3', ['_id' => 3, 'region' => 'sur', 'estado' => 'ok']);
        // Scope obligatorio: solo región norte.
        $this->grant($uid, $formId, view: true, rowFilter: ['conditions' => [['field' => 'region', 'values' => ['norte']]]]);
        $jar = $this->login('v@test.local', 'Secret123!');

        // Filtro avanzado: estado=ok → restringe DENTRO del scope (f1 únicamente).
        $filter = json_encode(['groups' => [['conditions' => [['field' => 'estado', 'op' => 'in', 'values' => ['ok']]]]]]);
        $res = $this->request('GET', "forms/$formId/submissions?filter=" . urlencode($filter), null, $jar);
        $this->assertSame(200, $res['status']);
        $this->assertSame(1, $res['json']['data']['total']);
        $this->assertSame('f1', $res['json']['data']['items'][0]['submission_uid']);

        // El filtro no puede AMPLIAR el scope: pedir región sur da 0 (f3 está fuera de alcance).
        $filter = json_encode(['groups' => [['conditions' => [['field' => 'region', 'op' => 'in', 'values' => ['sur']]]]]]);
        $res = $this->request('GET', "forms/$formId/submissions?filter=" . urlencode($filter), null, $jar);
        $this->assertSame(0, $res['json']['data']['total']);

        // El export respeta el mismo filtro (solo la fila f1).
        $filter = json_encode(['groups' => [['conditions' => [['field' => 'estado', 'op' => 'in', 'values' => ['ok']]]]]]);
        $csv = $this->request('GET', "forms/$formId/export?filter=" . urlencode($filter), null, $jar);
        $this->assertSame(200, $csv['status']);
        $this->assertSame(2, substr_count(trim($csv['raw']), "\n") + 1); // cabecera + 1 fila
        @unlink($jar);
    }

    public function testAdvancedFilterOnHiddenFieldIsRejected(): void
    {
        $uid = $this->seedUser('viewer', 'v@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId);
        $this->seedSubmission($formId, 'h1', ['_id' => 1, 'name' => 'Ana', 'secret' => 's1']);
        $this->grant($uid, $formId, view: true, fieldFilter: ['hidden' => ['secret']]);
        $jar = $this->login('v@test.local', 'Secret123!');

        // Filtrar por un campo oculto revelaría su contenido → 422.
        $filter = json_encode(['groups' => [['conditions' => [['field' => 'secret', 'op' => 'in', 'values' => ['s1']]]]]]);
        foreach (['submissions', 'export'] as $ep) {
            $res = $this->request('GET', "forms/$formId/$ep?filter=" . urlencode($filter), null, $jar);
            $this->assertSame(422, $res['status'], $ep);
        }
        @unlink($jar);
    }

    public function testScopeFieldsForViewerExcludesHiddenAndScopesValues(): void
    {
        $uid = $this->seedUser('viewer', 'v@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $schema = json_encode(['fields' => [
            'region' => ['type' => 'select_one r', 'leaf' => 'region'],
            'secret' => ['type' => 'text', 'leaf' => 'secret'],
            'estado' => ['type' => 'text', 'leaf' => 'estado'],
        ]]);
        $formId = $this->seedForm($accId, null, $schema);
        $this->seedSubmission($formId, 'v1', ['_id' => 1, 'region' => 'norte', 'estado' => 'ok']);
        $this->seedSubmission($formId, 'v2', ['_id' => 2, 'region' => 'sur', 'estado' => 'fuera']);
        $this->grant(
            $uid, $formId, view: true,
            rowFilter: ['conditions' => [['field' => 'region', 'values' => ['norte']]]],
            fieldFilter: ['hidden' => ['secret']]
        );
        $jar = $this->login('v@test.local', 'Secret123!');

        // La lista de campos excluye el oculto.
        $res = $this->request('GET', "forms/$formId/scope-fields", null, $jar);
        $this->assertSame(200, $res['status']);
        $keys = array_column($res['json']['data']['fields'], 'key');
        $this->assertContains('region', $keys);
        $this->assertNotContains('secret', $keys);

        // Los valores sugeridos respetan el scope por filas (no se fuga «fuera»).
        $res = $this->request('GET', "forms/$formId/scope-fields?values=estado", null, $jar);
        $this->assertSame(['ok'], $res['json']['data']['values']);

        // Pedir valores de un campo oculto → 404.
        $res = $this->request('GET', "forms/$formId/scope-fields?values=secret", null, $jar);
        $this->assertSame(404, $res['status']);
        @unlink($jar);
    }

    public function testSortByCalculatedDurationIsGlobal(): void
    {
        $this->seedUser('admin', 'admin@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId); // schema null → start/end por convención
        // Tres envíos con duraciones 10s / 1000s / 100s (start/end ISO en el payload).
        $this->seedSubmission($formId, 'd10',   ['_id' => 1, 'start' => '2024-01-01T10:00:00', 'end' => '2024-01-01T10:00:10']);
        $this->seedSubmission($formId, 'd1000', ['_id' => 2, 'start' => '2024-01-01T10:00:00', 'end' => '2024-01-01T10:16:40']);
        $this->seedSubmission($formId, 'd100',  ['_id' => 3, 'start' => '2024-01-01T10:00:00', 'end' => '2024-01-01T10:01:40']);
        $jar = $this->login('admin@test.local', 'Secret123!');

        $desc = $this->request('GET', "forms/$formId/submissions?sort=duration_desc", null, $jar);
        $this->assertSame(200, $desc['status']);
        $order = array_map(fn($i) => $i['submission_uid'], $desc['json']['data']['items']);
        $this->assertSame(['d1000', 'd100', 'd10'], $order);

        $asc = $this->request('GET', "forms/$formId/submissions?sort=duration_asc", null, $jar);
        $orderAsc = array_map(fn($i) => $i['submission_uid'], $asc['json']['data']['items']);
        $this->assertSame(['d10', 'd100', 'd1000'], $orderAsc);
        @unlink($jar);
    }

    public function testSortByReviewStatusFollowsFlowOrder(): void
    {
        $adminId = $this->seedUser('admin', 'admin@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId);
        $this->seedSubmission($formId, 'ap', ['_id' => 1]);
        $this->seedSubmission($formId, 'pe', ['_id' => 2]); // se queda pending
        $this->seedSubmission($formId, 're', ['_id' => 3]);
        ValidationStatus::recordReview('ap', $adminId, 'app', 'approved');
        ValidationStatus::recordReview('re', $adminId, 'app', 'rejected');
        $jar = $this->login('admin@test.local', 'Secret123!');

        // ASC = orden del flujo: pending → on_hold → approved → rejected.
        $asc = $this->request('GET', "forms/$formId/submissions?sort=review_asc", null, $jar);
        $this->assertSame(200, $asc['status']);
        $this->assertSame(['pe', 'ap', 're'], array_map(fn($i) => $i['submission_uid'], $asc['json']['data']['items']));

        $desc = $this->request('GET', "forms/$formId/submissions?sort=review_desc", null, $jar);
        $this->assertSame(['re', 'ap', 'pe'], array_map(fn($i) => $i['submission_uid'], $desc['json']['data']['items']));
        @unlink($jar);
    }

    public function testScopeTotalIsUnfilteredWhileTotalIsFiltered(): void
    {
        $adminId = $this->seedUser('admin', 'admin@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId);
        $this->seedSubmission($formId, 'a', ['_id' => 1, 'name' => 'Ana']);
        $this->seedSubmission($formId, 'b', ['_id' => 2, 'name' => 'Beto']);
        $this->seedSubmission($formId, 'c', ['_id' => 3, 'name' => 'Ana']);
        ValidationStatus::recordReview('a', $adminId, 'app', 'approved');
        $jar = $this->login('admin@test.local', 'Secret123!');

        // Sin filtro: total == scope_total.
        $all = $this->request('GET', "forms/$formId/submissions", null, $jar);
        $this->assertSame(3, $all['json']['data']['total']);
        $this->assertSame(3, $all['json']['data']['scope_total']);

        // Con filtro de estado: total baja, scope_total se mantiene (el denominador).
        $appr = $this->request('GET', "forms/$formId/submissions?review=approved", null, $jar);
        $this->assertSame(1, $appr['json']['data']['total']);
        $this->assertSame(3, $appr['json']['data']['scope_total']);

        // Con búsqueda: idem.
        $search = $this->request('GET', "forms/$formId/submissions?search=Ana", null, $jar);
        $this->assertSame(2, $search['json']['data']['total']);
        $this->assertSame(3, $search['json']['data']['scope_total']);
        @unlink($jar);
    }

    public function testAttachmentProxyRespectsRowScope(): void
    {
        $uid = $this->seedUser('viewer', 'v@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId);
        $att = [['uid' => 'a1', 'question_xpath' => 'foto', 'media_file_basename' => 'x.jpg', 'mimetype' => 'image/jpeg', 'download_url' => 'http://x/a1']];
        $this->seedSubmission($formId, 'in',  ['_id' => 1, 'prov' => '1', '_attachments' => $att]);
        $this->seedSubmission($formId, 'out', ['_id' => 2, 'prov' => '2', '_attachments' => $att]);
        $this->grant($uid, $formId, view: true,
            rowFilter: ['conditions' => [['field' => 'prov', 'values' => ['1']]]]);
        $jar = $this->login('v@test.local', 'Secret123!');

        // El adjunto de un envío fuera del alcance de filas es 404, como su detalle.
        $res = $this->request('GET', 'submissions/out/attachments/a1', null, $jar);
        $this->assertSame(404, $res['status']);
        @unlink($jar);
    }

    public function testExportCsvServesAttachmentWithBom(): void
    {
        $this->seedUser('admin', 'admin@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId);
        $this->seedSubmission($formId, 'u1', ['_id' => 1, 'name' => 'Ana']);
        $jar = $this->login('admin@test.local', 'Secret123!');

        $res = $this->request('GET', "forms/$formId/export", null, $jar);
        $this->assertSame(200, $res['status']);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $res['raw']); // BOM UTF-8
        $this->assertStringContainsString('Ana', $res['raw']);
        @unlink($jar);
    }

    public function testExportXlsxIsAValidZipRespectingScope(): void
    {
        $adminId = $this->seedUser('admin', 'admin@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId);
        $this->seedSubmission($formId, 'a', ['_id' => 1, 'name' => 'Ana']);
        $this->seedSubmission($formId, 'b', ['_id' => 2, 'name' => 'Beto']);
        ValidationStatus::recordReview('a', $adminId, 'app', 'approved');
        $jar = $this->login('admin@test.local', 'Secret123!');

        $res = $this->request('GET', "forms/$formId/export?format=xlsx", null, $jar);
        $this->assertSame(200, $res['status']);
        // .xlsx = ZIP: empieza por la firma «PK\x03\x04».
        $this->assertStringStartsWith("PK\x03\x04", $res['raw']);

        // El ZIP es válido y la hoja contiene los dos envíos (texto inline).
        $tmp = tempnam(sys_get_temp_dir(), 'km_xlsx_test_');
        file_put_contents($tmp, $res['raw']);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($tmp) === true);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($tmp);
        $this->assertIsString($sheet);
        $this->assertStringContainsString('Ana', $sheet);
        $this->assertStringContainsString('Beto', $sheet);

        // Alcance «solo aprobados»: solo Ana entra en la hoja.
        $res = $this->request('GET', "forms/$formId/export?format=xlsx&review=approved", null, $jar);
        file_put_contents($tmp, $res['raw']);
        $zip = new ZipArchive();
        $zip->open($tmp);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($tmp);
        $this->assertStringContainsString('Ana', $sheet);
        $this->assertStringNotContainsString('Beto', $sheet);
        @unlink($jar);
    }

    // ---------- revisión nov-2026 ----------

    public function testHiddenFieldCannotBeReachedWithQuotesOrBackslashes(): void
    {
        // RowScope::jsonPath descarta `"` y `\`: `se"cret` consultaba `secret`
        // saltándose la comprobación de campo oculto (que veía el texto crudo).
        $uid = $this->seedUser('viewer', 'v@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId);
        $this->seedSubmission($formId, 'h1', ['_id' => 1, 'name' => 'Ana', 'secret' => 's1']);
        $this->grant($uid, $formId, view: true, fieldFilter: ['hidden' => ['secret']]);
        $jar = $this->login('v@test.local', 'Secret123!');

        foreach (['se"cret', 'sec\\ret', '"secret"'] as $variant) {
            $res = $this->request('GET', "forms/$formId/scope-fields?values=" . urlencode($variant), null, $jar);
            $this->assertSame(404, $res['status'], "values=$variant");

            $filter = json_encode(['groups' => [['conditions' => [['field' => $variant, 'op' => 'in', 'values' => ['s1']]]]]]);
            foreach (['submissions', 'export'] as $ep) {
                $res = $this->request('GET', "forms/$formId/$ep?filter=" . urlencode($filter), null, $jar);
                $this->assertSame(422, $res['status'], "$ep filter=$variant");
            }
        }
        @unlink($jar);
    }

    public function testHiddenFieldInsideRepeatGroupIsStrippedFromListAndDetail(): void
    {
        $uid = $this->seedUser('viewer', 'v@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId);
        $this->seedSubmission($formId, 'r1', [
            '_id' => 1, 'name' => 'Ana',
            'hogar' => [['hogar/dni' => 'DNI-777', 'hogar/edad' => '9']],
            '_attachments' => [['uid' => 'att1', 'question_xpath' => 'hogar[1]/dni', 'filename' => 'u/dni-foto.jpg', 'mimetype' => 'image/jpeg']],
        ]);
        $this->grant($uid, $formId, view: true, fieldFilter: ['hidden' => ['hogar/dni']]);
        $jar = $this->login('v@test.local', 'Secret123!');

        foreach (["forms/$formId/submissions", "submissions/r1?form=$formId"] as $path) {
            $res = $this->request('GET', $path, null, $jar);
            $this->assertSame(200, $res['status'], $path);
            $this->assertStringNotContainsString('DNI-777', $res['raw'], $path);
            $this->assertStringNotContainsString('dni-foto', $res['raw'], $path);
            $this->assertStringContainsString('hogar\/edad', $res['raw'], $path);
        }
        @unlink($jar);
    }
}
