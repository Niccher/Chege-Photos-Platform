<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use App\Models\PhotoModel;
use App\Models\AuthTokenModel;

class Auth extends BaseController
{
    /**
     * Direct email/password API login is disabled — mobile devices must sign in
     * via the WebApp and pair using a single-use QR token (/api/v1/auth-with-token).
     *
     * @return ResponseInterface
     */
    public function login()
    {
        helper('audit');
        log_security_action('LOGIN_ATTEMPT', 'BLOCKED', [
            'method' => 'API_PASSWORD_DISABLED',
            'reason' => 'QR pairing required for mobile devices',
        ]);

        return $this->response->setJSON([
            'status'  => 'error',
            'message' => 'Direct email/password login is disabled on mobile. Sign in on the WebApp and scan a QR pairing code from Settings -> Access Tokens.',
        ])->setStatusCode(403);
    }

    /**
     * Mobile-initiated logout: revokes the calling device's Bearer access token
     * and records `logout_source = 'android'` + a `LOGGED_OUT_ANDROID` activity event.
     */
    public function logout()
    {
        try {
            helper('audit');
            $ctx = resolve_current_bearer_token_context();
            if ($ctx === null) {
                return $this->response->setJSON([
                    'status'  => 'error',
                    'message' => 'No active Bearer token found.',
                ])->setStatusCode(401);
            }

            $db  = \Config\Database::connect();
            $now = date('Y-m-d H:i:s');

            $db->table('auth_identities')
                ->where('id', $ctx['access_token_id'])
                ->where('user_id', $ctx['user_id'])
                ->where('type', 'access_token')
                ->delete();

            if ($ctx['auth_token_id'] !== null && $db->fieldExists('logged_out_at', 'tbl_auth_tokens')) {
                $db->table('tbl_auth_tokens')
                    ->where('id', $ctx['auth_token_id'])
                    ->where('user_id', $ctx['user_id'])
                    ->update([
                        'logged_out_at' => $now,
                        'logout_source' => 'android',
                    ]);
            }

            log_token_activity(
                'LOGGED_OUT_ANDROID',
                'Signed out from Android app',
                $ctx['user_id'],
                $ctx['auth_token_id'],
                $ctx['access_token_id']
            );
            log_security_action('DEVICE_LOGOUT', 'SUCCESS', [
                'source'          => 'android',
                'access_token_id' => $ctx['access_token_id'],
                'auth_token_id'   => $ctx['auth_token_id'],
            ], $ctx['user_id']);

            return $this->response->setJSON([
                'status'  => 'success',
                'message' => 'Device signed out and token revoked.',
            ]);
        } catch (\Throwable $e) {
            log_message('error', '[API Logout Error] ' . $e->getMessage());
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Logout failed.',
            ])->setStatusCode(500);
        }
    }

    public function authWithToken()
    {
        try {
            $rules = [
                'token'              => 'required|alpha_numeric|exact_length[8]',
                'device_id'          => 'required',
                'device_fingerprint' => 'required',
                'device_uuid'        => 'permit_empty',
                'os_version'         => 'permit_empty',
                'screen_metrics'     => 'permit_empty',
                'locale'             => 'permit_empty',
                'timezone'           => 'permit_empty',
                'kernel_version'     => 'permit_empty',
            ];

            if (! $this->validate($rules)) {
                return $this->response->setJSON([
                    'status'  => 'error',
                    'message' => $this->validator->getErrors(),
                ])->setStatusCode(400);
            }

            $tokenRaw = strtoupper($this->request->getPost('token'));
            $deviceId = substr((string) $this->request->getPost('device_id'), 0, 255);
            $deviceFingerprint = (string) $this->request->getPost('device_fingerprint');
            $rawDeviceName = trim((string) ($this->request->getPost('device_name') ?: 'Unknown Device'));
            $rawDeviceBrand = trim((string) ($this->request->getPost('device_brand') ?? ''));

            // Infer brand from legacy "Brand Model" strings if device_brand was not explicitly sent
            if ($rawDeviceBrand === '' && str_contains($rawDeviceName, ' ')) {
                $parts = preg_split('/\s+/', $rawDeviceName, 2);
                $rawDeviceBrand = trim((string) ($parts[0] ?? ''));
            }
            $deviceBrand = $rawDeviceBrand !== '' ? substr(ucfirst(strtolower($rawDeviceBrand)), 0, 100) : null;
            $deviceName  = substr($rawDeviceName, 0, 255);

            $deviceUuid = $this->request->getPost('device_uuid') ? substr((string) $this->request->getPost('device_uuid'), 0, 36) : null;
            $osVersion = $this->request->getPost('os_version') ? substr((string) $this->request->getPost('os_version'), 0, 50) : null;
            $screenMetrics = $this->request->getPost('screen_metrics') ? substr((string) $this->request->getPost('screen_metrics'), 0, 50) : null;
            $locale = $this->request->getPost('locale') ? substr((string) $this->request->getPost('locale'), 0, 10) : null;
            $timezone = $this->request->getPost('timezone') ? substr((string) $this->request->getPost('timezone'), 0, 50) : null;
            $kernelVersion = $this->request->getPost('kernel_version') ? substr((string) $this->request->getPost('kernel_version'), 0, 255) : null;

            $db        = \Config\Database::connect();
            $hasAudit  = $db->fieldExists('last_tested_at', 'tbl_auth_tokens');
            $hasBrand  = $db->fieldExists('device_brand', 'tbl_auth_tokens');
            $hasAtId   = $db->fieldExists('access_token_id', 'tbl_auth_tokens');
            $now       = date('Y-m-d H:i:s');

            $model     = new AuthTokenModel();
            $tokenHash = hash('sha256', $tokenRaw);
            $record    = $model
                ->groupStart()
                    ->where('token', $tokenHash)
                    ->orWhere('token', $tokenRaw)
                ->groupEnd()
                ->first();

            if (! $record) {
                helper('audit');
                log_security_action('TOKEN_AUTH', 'FAILURE', [
                    'reason'       => 'Invalid token.',
                    'device_name'  => $deviceName,
                    'device_brand' => $deviceBrand,
                ]);
                return $this->response->setJSON([
                    'status'  => 'error',
                    'message' => 'Invalid or already used token.',
                ])->setStatusCode(401);
            }

            if ((int) ($record['is_used'] ?? 0) === 1) {
                if ($hasAudit) {
                    $db->table('tbl_auth_tokens')
                        ->where('id', $record['id'])
                        ->set('attempt_count', 'attempt_count + 1', false)
                        ->update([
                            'last_tested_at' => $now,
                            'last_error'     => 'Token already used (replay blocked)',
                        ]);
                }
                helper('audit');
                log_token_activity(
                    'AUTH_FAILED',
                    'Blocked replay attempt from ' . trim(($deviceBrand ? $deviceBrand . ' ' : '') . $deviceName),
                    (int) $record['user_id'],
                    (int) $record['id'],
                    ! empty($record['access_token_id']) ? (int) $record['access_token_id'] : null
                );
                log_security_action('TOKEN_AUTH', 'FAILURE', [
                    'token_id'     => (int) $record['id'],
                    'reason'       => 'Token already used.',
                    'device_name'  => $deviceName,
                    'device_brand' => $deviceBrand,
                ], (int) $record['user_id']);
                return $this->response->setJSON([
                    'status'  => 'error',
                    'message' => 'Invalid or already used token.',
                ])->setStatusCode(401);
            }

            if (! empty($record['expires_at']) && strtotime((string) $record['expires_at']) < time()) {
                if ($hasAudit) {
                    $failUpdate = [
                        'last_tested_at' => $now,
                        'last_status'    => 'failed',
                        'last_error'     => 'Pairing token expired',
                        'device_name'    => $deviceName,
                    ];
                    if ($hasBrand && $deviceBrand !== null) {
                        $failUpdate['device_brand'] = $deviceBrand;
                    }
                    $db->table('tbl_auth_tokens')
                        ->where('id', $record['id'])
                        ->set('attempt_count', 'attempt_count + 1', false)
                        ->update($failUpdate);
                }
                helper('audit');
                log_token_activity(
                    'AUTH_FAILED',
                    'Expired QR token scanned by ' . trim(($deviceBrand ? $deviceBrand . ' ' : '') . $deviceName),
                    (int) $record['user_id'],
                    (int) $record['id'],
                    null
                );
                log_security_action('TOKEN_AUTH', 'FAILURE', [
                    'token_id'     => (int) $record['id'],
                    'reason'       => 'Pairing token expired.',
                    'device_name'  => $deviceName,
                    'device_brand' => $deviceBrand,
                ], (int) $record['user_id']);
                return $this->response->setJSON([
                    'status'  => 'error',
                    'message' => 'Pairing token has expired. Please generate a new one.',
                ])->setStatusCode(401);
            }

            // Atomically consume token (prevents TOCTOU concurrent replay)
            $consumeData = [
                'is_used'            => 1,
                'used_at'            => $now,
                'device_id'          => $deviceId,
                'device_uuid'        => $deviceUuid,
                'device_name'        => $deviceName,
                'device_fingerprint' => $deviceFingerprint,
                'os_version'         => $osVersion,
                'screen_metrics'     => $screenMetrics,
                'locale'             => $locale,
                'timezone'           => $timezone,
                'kernel_version'     => $kernelVersion,
            ];
            if ($hasBrand) {
                $consumeData['device_brand'] = $deviceBrand;
            }
            if ($hasAudit) {
                $consumeData['last_tested_at'] = $now;
                $consumeData['last_status']    = 'success';
                $consumeData['last_error']     = null;
            }

            $consumeBuilder = $db->table('tbl_auth_tokens')
                ->where('id', $record['id'])
                ->where('is_used', 0);
            if ($hasAudit) {
                $consumeBuilder->set('attempt_count', 'attempt_count + 1', false);
            }
            $consumeBuilder->update($consumeData);

            if ($db->affectedRows() !== 1) {
                helper('audit');
                log_token_activity(
                    'AUTH_FAILED',
                    'Blocked replay attempt from ' . trim(($deviceBrand ? $deviceBrand . ' ' : '') . $deviceName),
                    (int) $record['user_id'],
                    (int) $record['id'],
                    ! empty($record['access_token_id']) ? (int) $record['access_token_id'] : null
                );
                log_security_action('TOKEN_AUTH', 'FAILURE', [
                    'token_id' => (int) $record['id'],
                    'reason'   => 'Token already consumed concurrently.',
                ], (int) $record['user_id']);
                return $this->response->setJSON([
                    'status'  => 'error',
                    'message' => 'Invalid or already used token.',
                ])->setStatusCode(401);
            }

            // Get the user who generated the token
            $userModel = auth()->getProvider();
            $user = $userModel->findById($record['user_id']);

            if (! $user) {
                if ($hasAudit) {
                    $db->table('tbl_auth_tokens')
                        ->where('id', $record['id'])
                        ->update([
                            'last_status' => 'failed',
                            'last_error'  => 'Token owner not found',
                        ]);
                }
                helper('audit');
                log_token_activity(
                    'AUTH_FAILED',
                    'Token owner not found during QR authentication',
                    (int) $record['user_id'],
                    (int) $record['id'],
                    null
                );
                log_security_action('TOKEN_AUTH', 'FAILURE', [
                    'token_id' => (int) $record['id'],
                    'reason'   => 'Token owner not found.',
                ]);
                return $this->response->setJSON([
                    'status'  => 'error',
                    'message' => 'Token owner not found.',
                ])->setStatusCode(500);
            }

            $scopes = ['*'];
            if (!empty($record['scopes'])) {
                $decoded = json_decode($record['scopes'], true);
                if (is_array($decoded)) {
                    $scopes = $decoded;
                }
            }

            $displayLabel = ($deviceBrand && ! str_starts_with(strtolower($deviceName), strtolower($deviceBrand)))
                ? "{$deviceBrand} {$deviceName}"
                : $deviceName;
            $token = $user->generateAccessToken($displayLabel . ' (token)', $scopes);

            if ($hasAtId && ! empty($token->id)) {
                $db->table('tbl_auth_tokens')
                    ->where('id', $record['id'])
                    ->update(['access_token_id' => (int) $token->id]);
            }

            helper('audit');
            log_token_activity(
                'PAIRED',
                'Authenticated via QR code (' . $displayLabel . ')',
                (int) $user->id,
                (int) $record['id'],
                isset($token->id) ? (int) $token->id : null
            );
            log_security_action('NEW_DEVICE_REGISTERED', 'SUCCESS', [
                'token_id'        => (int) $record['id'],
                'access_token_id' => isset($token->id) ? (int) $token->id : null,
                'device_id'       => $deviceId,
                'device_name'     => $deviceName,
                'device_brand'    => $deviceBrand,
                'method'          => 'API_TOKEN_AUTH'
            ], $user->id);

            $photoModel = new PhotoModel();
            $lastPhoto = $photoModel->where('user_id', $user->id)
                                    ->orderBy('created_at', 'DESC')
                                    ->first();

            return $this->response->setJSON([
                'status'       => 'success',
                'access_token' => $token->raw_token,
                'user'         => [
                    'id'          => $user->id,
                    'email'       => $user->email,
                    'username'    => $user->username,
                    'created_at'  => $user->created_at ? $user->created_at->format('Y-m-d H:i:s') : null,
                    'last_upload' => $lastPhoto ? ($lastPhoto['created_at'] ?? null) : null,
                ],
            ]);
        } catch (\Throwable $e) {
            log_message('error', '[API Token Auth Error] ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Server Error: ' . $e->getMessage(),
            ])->setStatusCode(500);
        }
    }
}
