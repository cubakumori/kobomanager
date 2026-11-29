<?php
/**
 * POST /api/v1/profile/totp/init   (usuario autenticado)
 *
 * Arranca (o reinicia) el enrolamiento 2FA: genera un secreto TOTP nuevo, lo
 * guarda CIFRADO (TokenVault) con la activación pendiente (totp_enabled_at NULL)
 * y devuelve el secreto en base32 + el URI otpauth:// para el QR. No toca un 2FA
 * ya ACTIVO: para regenerarlo hay que desactivarlo antes (con código).
 *
 * Body: { password }  — la contraseña ACTUAL. Sin ella, quien tuviera una sesión
 * ajena abierta (equipo desatendido, cookie robada) podría enrolar SU autenticador
 * y dejar fuera al titular; igual que el cambio de contraseña, exige probar que
 * quien lo pide conoce la credencial.
 */

$user = Auth::require();

if (Request::method() !== 'POST') {
    ErrorResponse::send('VALIDATION_ERROR', 'Método no permitido', 405);
}

$row = DB::run('SELECT totp_enabled_at, password_hash FROM users WHERE id = ?', [$user['id']])->fetch();
$password = (string) (Request::json()['password'] ?? '');
if ($password === '' || !password_verify($password, (string) $row['password_hash'])) {
    ErrorResponse::send('PASSWORD_INCORRECT');
}
if ($row['totp_enabled_at'] !== null) {
    ErrorResponse::send('VALIDATION_ERROR', 'El 2FA ya está activo; desactívalo antes de re-enrolar');
}

$secret = Totp::generateSecret();
DB::run(
    'UPDATE users SET totp_secret = ?, totp_enabled_at = NULL,
            totp_recovery_codes = NULL, totp_last_step = NULL WHERE id = ?',
    [TokenVault::encrypt($secret), $user['id']]
);

ErrorResponse::ok([
    'secret'      => $secret,
    'otpauth_uri' => Totp::otpauthUri($secret, $user['email']),
]);
