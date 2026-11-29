<?php

declare(strict_types=1);

require_once __DIR__ . '/HttpTestCase.php';

/**
 * Integración HTTP: edición de un envío. La escritura va a un STUB de Kobo
 * (tests/kobo_stub.php), que reproduce el contrato real: una edición devuelve un
 * `_uuid` NUEVO y responde HTTP 200 aunque falle (failures>0). Cubre la migración de la
 * clave de caché + el arrastre del historial de revisiones, y la detección de fallos.
 */
final class EditHttpTest extends HttpTestCase
{
    public function testEditMigratesUuidCacheAndReviews(): void
    {
        $adminId = $this->seedUser('admin', 'admin@test.local', 'Secret123!');
        $accId   = $this->seedAccount(); // → stub de Kobo
        $formId  = $this->seedForm($accId);
        $this->seedSubmission($formId, 'e1', ['_id' => 5001, 'name' => 'Ana']);
        // Una revisión previa que debe seguir al envío tras la edición.
        ValidationStatus::recordReview('e1', $adminId, 'app', 'on_hold', 'antes de editar');

        $jar = $this->login('admin@test.local', 'Secret123!');
        $res = $this->request('PUT', 'submissions/e1', ['data' => ['name' => 'Bea']], $jar);

        $this->assertSame(200, $res['status'], $res['raw']);
        $newUid = $res['json']['data']['submission_uid'];
        $this->assertNotSame('e1', $newUid, 'el _uuid debería cambiar tras una edición');

        // Caché: la clave migró al nuevo uid, el valor se actualizó y el payload._uuid coincide.
        $row = DB::run('SELECT submission_uid, json_payload, search_text FROM submissions_cache WHERE form_id = ?', [$formId])->fetch();
        $this->assertSame($newUid, $row['submission_uid']);
        $payload = json_decode($row['json_payload'], true);
        $this->assertSame('Bea', $payload['name']);
        $this->assertSame($newUid, $payload['_uuid']);
        $this->assertStringContainsString('Bea', $row['search_text']);

        // El historial de revisiones siguió al nuevo uid.
        $this->assertSame(0, (int) DB::run('SELECT COUNT(*) c FROM submission_reviews WHERE submission_uid = ?', ['e1'])->fetch()['c']);
        $this->assertSame(1, (int) DB::run('SELECT COUNT(*) c FROM submission_reviews WHERE submission_uid = ?', [$newUid])->fetch()['c']);

        // Rutas: uid viejo → 404, uid nuevo → 200.
        $this->assertSame(404, $this->request('GET', 'submissions/e1', null, $jar)['status']);
        $this->assertSame(200, $this->request('GET', "submissions/$newUid", null, $jar)['status']);
        @unlink($jar);
    }

    public function testBulkFailureSurfacesError(): void
    {
        $this->seedUser('admin', 'admin@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId);
        $this->seedSubmission($formId, 'e1', ['_id' => 5001, 'name' => 'Ana']);
        $jar = $this->login('admin@test.local', 'Secret123!');

        // El stub devuelve failures>0 ante la clave `force_fail` (HTTP 200) → KOBO_EDIT_FAILED.
        $res = $this->request('PUT', 'submissions/e1', ['data' => ['force_fail' => 'x']], $jar);
        $this->assertSame(502, $res['status']);
        $this->assertSame('KOBO_EDIT_FAILED', $res['json']['error']['code']);

        // La caché no cambió.
        $payload = json_decode(DB::run('SELECT json_payload FROM submissions_cache WHERE submission_uid = ?', ['e1'])->fetch()['json_payload'], true);
        $this->assertSame('Ana', $payload['name']);
        @unlink($jar);
    }

    public function testCannotEditMetadataFields(): void
    {
        $this->seedUser('admin', 'admin@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId);
        $this->seedSubmission($formId, 'm1', [
            '_id' => 7001, 'name' => 'Ana', 'start' => '2024-01-01T08:00:00',
            'today' => '2024-01-01', 'deviceid' => 'dev123', '__version__' => 'vABC',
            'meta/instanceID' => 'uuid:zzz',
        ]);
        $jar = $this->login('admin@test.local', 'Secret123!');

        // Cada metadato se rechaza (422) y nada se escribe en Kobo.
        foreach (['start', 'today', 'deviceid', '__version__', 'meta/instanceID'] as $meta) {
            $res = $this->request('PUT', 'submissions/m1', ['data' => [$meta => 'x']], $jar);
            $this->assertSame(422, $res['status'], "editar $meta debería fallar: " . $res['raw']);
            $this->assertSame('VALIDATION_ERROR', $res['json']['error']['code'], $meta);
        }
        // Una pregunta real sí se puede editar.
        $this->assertSame(200, $this->request('PUT', 'submissions/m1', ['data' => ['name' => 'Bea']], $jar)['status']);
        @unlink($jar);
    }

    public function testViewerWithoutEditCannotEdit(): void
    {
        $uid = $this->seedUser('viewer', 'v@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId);
        $this->seedSubmission($formId, 'e1', ['_id' => 5001, 'name' => 'Ana']);
        $this->grant($uid, $formId, view: true, edit: false);
        $jar = $this->login('v@test.local', 'Secret123!');

        $res = $this->request('PUT', 'submissions/e1', ['data' => ['name' => 'Bea']], $jar);
        $this->assertSame(403, $res['status']);
        @unlink($jar);
    }

    public function testCannotEditHiddenField(): void
    {
        $uid = $this->seedUser('viewer', 'v@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId);
        $this->seedSubmission($formId, 'e1', ['_id' => 5001, 'name' => 'Ana', 'secret' => 's']);
        $this->grant($uid, $formId, view: true, edit: true, fieldFilter: ['hidden' => ['secret']]);
        $jar = $this->login('v@test.local', 'Secret123!');

        // Editar un campo oculto se comporta como inexistente (404).
        $res = $this->request('PUT', 'submissions/e1', ['data' => ['secret' => 'x']], $jar);
        $this->assertSame(404, $res['status']);
        @unlink($jar);
    }

    public function testCannotEditReadonlyField(): void
    {
        $uid = $this->seedUser('viewer', 'v@test.local', 'Secret123!');
        $accId  = $this->seedAccount();
        $formId = $this->seedForm($accId);
        $this->seedSubmission($formId, 'e2', ['_id' => 5002, 'name' => 'Ana', 'dni' => '123']);
        $this->grant($uid, $formId, view: true, edit: true, fieldFilter: ['readonly' => ['dni']]);
        $jar = $this->login('v@test.local', 'Secret123!');

        // Editar un campo de solo lectura se RECHAZA explícitamente (422), aunque
        // vaya acompañado de campos editables: nada se escribe a medias en Kobo.
        $res = $this->request('PUT', 'submissions/e2', ['data' => ['name' => 'Eva', 'dni' => '999']], $jar);
        $this->assertSame(422, $res['status']);
        $this->assertSame('VALIDATION_ERROR', $res['json']['error']['code']);
        $row = DB::run('SELECT json_payload FROM submissions_cache WHERE submission_uid = ?', ['e2'])->fetch();
        $payload = json_decode($row['json_payload'], true);
        $this->assertSame('Ana', $payload['name']); // nada cambió
        $this->assertSame('123', $payload['dni']);
        @unlink($jar);
    }

    public function testEditResponseDoesNotReturnHiddenFields(): void
    {
        // El PUT devolvía el payload completo tal como quedó en Kobo, sin el recorte
        // de columnas que sí aplica el GET.
        $uid = $this->seedUser('viewer', 'ed@test.local', 'Secret123!');
        $accId  = $this->seedAccount(self::koboBase());
        $formId = $this->seedForm($accId);
        $this->seedSubmission($formId, 'e1', ['_id' => 11, '_uuid' => 'e1', 'name' => 'Ana', 'secret' => 'TOP-SECRET']);
        $this->grant($uid, $formId, view: true, edit: true, fieldFilter: ['hidden' => ['secret']]);
        $jar = $this->login('ed@test.local', 'Secret123!');

        $res = $this->request('PUT', "submissions/e1?form=$formId", ['data' => ['name' => 'Ana María']], $jar);
        $this->assertSame(200, $res['status'], $res['raw']);
        $this->assertSame('Ana María', $res['json']['data']['data']['name']);
        $this->assertArrayNotHasKey('secret', $res['json']['data']['data']);
        $this->assertStringNotContainsString('TOP-SECRET', $res['raw']);
        @unlink($jar);
    }
}
