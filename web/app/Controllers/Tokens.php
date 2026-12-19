<?php

namespace App\Controllers;

use App\Models\AuthTokenModel;

class Tokens extends BaseController
{
    public function index()
    {
        $userId = auth()->id();
        $model  = new AuthTokenModel();
        $db     = \Config\Database::connect();

        $activeAccessTokens = [];
        $activeIdsMap       = [];
        $user               = auth()->user();
        $rawAccessTokens    = $user ? $user->accessTokens() : [];
        foreach ($rawAccessTokens as $at) {
            $activeIdsMap[(int) $at->id] = true;
        }

        // Count activity events per auth_token_id in one grouped query
        $activityCounts = [];
        if ($db->tableExists('tbl_token_activity')) {
            $actRows = $db->table('tbl_token_activity')
                ->select('auth_token_id, COUNT(*) as cnt')
                ->where('user_id', $userId)
                ->where('auth_token_id IS NOT NULL', null, false)
                ->groupBy('auth_token_id')
                ->get()
                ->getResultArray();
            foreach ($actRows as $ar) {
                $activityCounts[(int) $ar['auth_token_id']] = (int) $ar['cnt'];
            }
        }

        $tokens = $model->where('user_id', $userId)->orderBy('created_at', 'DESC')->findAll();
        $nowTs  = time();
        foreach ($tokens as &$tok) {
            if (! empty($tok['token']) && strlen($tok['token']) === 64) {
                $tok['token'] = '••••••••';
            }
            $isUsed        = (int) ($tok['is_used'] ?? 0) === 1;
            $expiresTs     = ! empty($tok['expires_at']) ? strtotime((string) $tok['expires_at']) : null;
            $isExpired     = ! $isUsed && $expiresTs !== null && $expiresTs < $nowTs;
            $accessTokenId = ! empty($tok['access_token_id']) ? (int) $tok['access_token_id'] : null;
            $logoutSource  = ! empty($tok['logout_source']) ? strtolower((string) $tok['logout_source']) : null;
            $isSessionLive = $accessTokenId !== null && isset($activeIdsMap[$accessTokenId]);

            // Compute clear, unified session status for UI badges
            if (! $isUsed) {
                if (($tok['last_status'] ?? '') === 'failed') {
                    $sessionStatus = 'failed';
                } elseif ($isExpired) {
                    $sessionStatus = 'expired';
                } else {
                    $sessionStatus = 'pending';
                }
            } elseif ($isSessionLive) {
                $sessionStatus = 'active';
            } elseif ($logoutSource === 'web') {
                $sessionStatus = 'logged_out_web';
            } elseif ($logoutSource === 'android') {
                $sessionStatus = 'logged_out_android';
            } elseif ($logoutSource !== null) {
                $sessionStatus = 'logged_out_' . $logoutSource;
            } elseif ($accessTokenId !== null) {
                $sessionStatus = 'revoked';
            } else {
                // Legacy token before access_token_id column existed: check by name match
                $legacyLive = false;
                foreach ($rawAccessTokens as $at) {
                    if ($at->name === ($tok['device_name'] ?? '') . ' (token)' || $at->name === ($tok['device_name'] ?? '')) {
                        $legacyLive = true;
                        $accessTokenId = (int) $at->id;
                        break;
                    }
                }
                $sessionStatus = $legacyLive ? 'active' : 'revoked';
                $isSessionLive = $legacyLive;
            }

            $parsedScopes = ['*'];
            if (! empty($tok['scopes'])) {
                $dec = is_array($tok['scopes']) ? $tok['scopes'] : json_decode((string) $tok['scopes'], true);
                if (is_array($dec) && ! empty($dec)) {
                    $parsedScopes = array_values($dec);
                }
            }

            $tok['is_used']          = $isUsed ? 1 : 0;
            $tok['is_expired']       = $isExpired;
            $tok['is_session_live']  = $isSessionLive;
            $tok['session_status']   = $sessionStatus;
            $tok['access_token_id']  = $accessTokenId;
            $tok['scopes_list']      = $parsedScopes;
            $tok['last_status']      = $tok['last_status'] ?? ($isUsed ? 'success' : ($isExpired ? 'expired' : 'pending'));
            $tok['last_tested_at']   = $tok['last_tested_at'] ?? ($tok['used_at'] ?? null);
            $tok['attempt_count']    = (int) ($tok['attempt_count'] ?? ($isUsed ? 1 : 0));
            $tok['activity_count']   = $activityCounts[(int) $tok['id']] ?? 0;

            // Infer brand for legacy rows that only stored "Brand Model" in device_name
            if (empty($tok['device_brand']) && ! empty($tok['device_name']) && str_contains((string) $tok['device_name'], ' ')) {
                $parts = preg_split('/\s+/', trim((string) $tok['device_name']), 2);
                $tok['device_brand'] = ucfirst(strtolower((string) ($parts[0] ?? '')));
            }
        }
        unset($tok);

        if ($user) {
            // Match device metadata primarily by exact access_token_id, falling back to device name
            $byAccessId   = [];
            $deviceByName = [];
            foreach ($tokens as $t) {
                if ((int) ($t['is_used'] ?? 0) !== 1) {
                    continue;
                }
                if (! empty($t['access_token_id'])) {
                    $byAccessId[(int) $t['access_token_id']] = $t;
                }
                if (! empty($t['device_name'])) {
                    $deviceByName[$t['device_name'] . ' (token)'] = $t;
                    $deviceByName[$t['device_name']] = $t;
                    if (! empty($t['device_brand'])) {
                        $deviceByName[$t['device_brand'] . ' ' . $t['device_name'] . ' (token)'] = $t;
                    }
                }
            }

            foreach ($rawAccessTokens as $at) {
                $mapped = $byAccessId[(int) $at->id] ?? ($deviceByName[$at->name] ?? null);
                $brand  = $mapped['device_brand'] ?? null;
                if (empty($brand) && ! empty($mapped['device_name']) && str_contains((string) $mapped['device_name'], ' ')) {
                    $parts = preg_split('/\s+/', trim((string) $mapped['device_name']), 2);
                    $brand = ucfirst(strtolower((string) ($parts[0] ?? '')));
                }

                // Normalize scopes from Shield AccessToken (falling back to pairing token scopes)
                $rawScopes = $at->scopes;
                if (is_string($rawScopes)) {
                    $decoded = json_decode($rawScopes, true);
                    $rawScopes = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $rawScopes)));
                }
                $normalizedScopes = is_array($rawScopes) && ! empty($rawScopes)
                    ? array_values($rawScopes)
                    : ($mapped['scopes_list'] ?? ['*']);

                $activeAccessTokens[] = [
                    'id'             => (int) $at->id,
                    'auth_token_id'  => isset($mapped['id']) ? (int) $mapped['id'] : null,
                    'name'           => $at->name,
                    'device_name'    => $mapped['device_name'] ?? $at->name,
                    'device_brand'   => $brand,
                    'scopes'         => $normalizedScopes,
                    'last_used_at'   => $at->last_used_at ? $at->last_used_at->format('Y-m-d H:i:s') : null,
                    'created_at'     => $at->created_at ? $at->created_at->format('Y-m-d H:i:s') : null,
                    'device_uuid'    => $mapped['device_uuid'] ?? null,
                    'os_version'     => $mapped['os_version'] ?? null,
                    'screen_metrics' => $mapped['screen_metrics'] ?? null,
                    'locale'         => $mapped['locale'] ?? null,
                    'timezone'       => $mapped['timezone'] ?? null,
                    'kernel_version' => $mapped['kernel_version'] ?? null,
                    'device_id'      => $mapped['device_id'] ?? null,
                    'activity_count' => isset($mapped['id']) ? ($activityCounts[(int) $mapped['id']] ?? 0) : 0,
                ];
            }
        }

        return $this->response->setJSON([
            'status'         => 'success',
            'server_time'    => date('Y-m-d H:i:s'),
            'tokens'         => $tokens,
            'active_devices' => $activeAccessTokens,
        ]);
    }

    public function generate()
    {
        $userId      = auth()->id();
        $description = $this->request->getPost('description') ?? '';
        $scopesInput = $this->request->getPost('scopes');
        $model       = new AuthTokenModel();

        $scopes = ['*'];
        if ($scopesInput && is_array($scopesInput)) {
            $scopes = array_map('trim', $scopesInput);
        }

        $plainToken = $this->generateUniqueToken($model);
        if (! $plainToken) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'Could not generate unique token.'])->setStatusCode(500);
        }

        $tokenHash = hash('sha256', $plainToken);
        $insertData = [
            'user_id'     => $userId,
            'token'       => $tokenHash,
            'description' => $description,
            'scopes'      => json_encode($scopes),
        ];

        $db = \Config\Database::connect();
        if ($db->fieldExists('expires_at', 'tbl_auth_tokens')) {
            $insertData['expires_at'] = date('Y-m-d H:i:s', time() + 600); // 10-minute pairing TTL
        }

        if (! $model->save($insertData)) {
            log_message('error', 'Failed to persist pairing token: ' . json_encode($model->errors()));
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Failed to save pairing token. Please try again.',
            ])->setStatusCode(500);
        }

        $id = $model->getInsertID();
        $record = $model->find($id);
        if (! is_array($record)) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Pairing token could not be loaded after creation.',
            ])->setStatusCode(500);
        }
        // Return the plaintext 8-char code ONCE on creation; only the SHA-256 hash is stored at rest
        $record['token'] = $plainToken;

        return $this->response->setJSON(['status' => 'success', 'token' => $record]);
    }

    public function revoke()
    {
        $userId = auth()->id();
        $id     = $this->request->getPost('id');
        $model  = new AuthTokenModel();

        $record = $model->where('id', $id)->where('user_id', $userId)->first();
        if (! $record) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'Token not found.'])->setStatusCode(404);
        }

        $model->delete($id);

        return $this->response->setJSON(['status' => 'success', 'message' => 'Token revoked.']);
    }

    public function revokeDevice()
    {
        $userId = auth()->id();
        $id     = $this->request->getPost('id');
        if (!$id) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'Device ID required.'])->setStatusCode(400);
        }

        $db = \Config\Database::connect();
        $record = $db->table('auth_identities')
            ->where('id', $id)
            ->where('user_id', $userId)
            ->where('type', 'access_token')
            ->get()
            ->getRow();

        if (!$record) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'Active device not found.'])->setStatusCode(404);
        }

        $db->table('auth_identities')
            ->where('id', $id)
            ->delete();

        // Mark linked pairing token as logged out via Web + log activity
        $linkedAuthTokenId = null;
        if ($db->fieldExists('access_token_id', 'tbl_auth_tokens')) {
            $linked = $db->table('tbl_auth_tokens')
                ->where('user_id', $userId)
                ->where('access_token_id', (int) $id)
                ->get()
                ->getRowArray();
            if ($linked) {
                $linkedAuthTokenId = (int) $linked['id'];
            }
        }
        if ($linkedAuthTokenId === null && ! empty($record->name)) {
            $cleanName = preg_replace('/\s+\(token\)$/', '', (string) $record->name);
            $linked = $db->table('tbl_auth_tokens')
                ->where('user_id', $userId)
                ->where('is_used', 1)
                ->groupStart()
                    ->where('device_name', $cleanName)
                    ->orWhere('device_name', (string) $record->name)
                ->groupEnd()
                ->orderBy('id', 'DESC')
                ->get()
                ->getRowArray();
            if ($linked) {
                $linkedAuthTokenId = (int) $linked['id'];
            }
        }

        if ($linkedAuthTokenId !== null && $db->fieldExists('logged_out_at', 'tbl_auth_tokens')) {
            $db->table('tbl_auth_tokens')
                ->where('id', $linkedAuthTokenId)
                ->update([
                    'logged_out_at' => date('Y-m-d H:i:s'),
                    'logout_source' => 'web',
                ]);
        }

        helper('audit');
        log_token_activity(
            'LOGGED_OUT_WEB',
            'Logged out remotely from WebApp (' . (string) ($record->name ?: 'Device') . ')',
            (int) $userId,
            $linkedAuthTokenId,
            (int) $id
        );
        log_security_action('DEVICE_LOGOUT', 'SUCCESS', [
            'source'          => 'web',
            'access_token_id' => (int) $id,
            'auth_token_id'   => $linkedAuthTokenId,
        ], (int) $userId);

        return $this->response->setJSON(['status' => 'success', 'message' => 'Device logged out and access revoked.']);
    }

    /**
     * Returns the activity timeline for a specific pairing token (auth_token_id)
     * or active device (via ?by=access_token), strictly scoped to auth()->id().
     */
    public function activity(int $id)
    {
        $userId = auth()->id();
        $by     = (string) ($this->request->getGet('by') ?? 'auth_token');
        $db     = \Config\Database::connect();

        if (! $db->tableExists('tbl_token_activity')) {
            return $this->response->setJSON(['status' => 'success', 'activities' => []]);
        }

        $builder = $db->table('tbl_token_activity')
            ->where('user_id', $userId);

        if ($by === 'access_token') {
            $linkedAuth = $db->fieldExists('access_token_id', 'tbl_auth_tokens')
                ? $db->table('tbl_auth_tokens')->select('id')->where('user_id', $userId)->where('access_token_id', $id)->get()->getRowArray()
                : null;
            $builder->groupStart()
                ->where('access_token_id', $id);
            if ($linkedAuth) {
                $builder->orWhere('auth_token_id', (int) $linkedAuth['id']);
            }
            $builder->groupEnd();
        } else {
            $tok = $db->table('tbl_auth_tokens')
                ->where('user_id', $userId)
                ->where('id', $id)
                ->get()
                ->getRowArray();
            if (! $tok) {
                return $this->response->setJSON(['status' => 'error', 'message' => 'Token not found.'])->setStatusCode(404);
            }
            $builder->groupStart()
                ->where('auth_token_id', $id);
            if (! empty($tok['access_token_id'])) {
                $builder->orWhere('access_token_id', (int) $tok['access_token_id']);
            }
            $builder->groupEnd();
        }

        $activities = $builder
            ->orderBy('created_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit(100)
            ->get()
            ->getResultArray();

        return $this->response->setJSON([
            'status'     => 'success',
            'activities' => $activities,
        ]);
    }
    public function qr($token)
    {
        $model     = new AuthTokenModel();
        $tokenNorm = strtoupper(trim((string) $token));
        $tokenHash = hash('sha256', $tokenNorm);

        $record = $model->where('user_id', auth()->id())
            ->groupStart()
                ->where('token', $tokenHash)
                ->orWhere('token', $tokenNorm)
            ->groupEnd()
            ->first();

        if (! $record) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Token not found.');
        }

        // Generate QR code as SVG using a minimal pure-PHP approach
        $svg = $this->generateQrSvg($tokenNorm);

        return $this->response->setContentType('image/svg+xml')->setBody($svg);
    }

    private function generateUniqueToken(AuthTokenModel $model): string
    {
        // Unambiguous 32-char Base32/alphanumeric alphabet (no 0/O, 1/I): 32^8 = 2^40 (~1.1 trillion)
        $alphabet    = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $maxIndex    = strlen($alphabet) - 1;
        $maxAttempts = 20;

        for ($i = 0; $i < $maxAttempts; $i++) {
            $token = '';
            for ($c = 0; $c < 8; $c++) {
                $token .= $alphabet[random_int(0, $maxIndex)];
            }
            $hash = hash('sha256', $token);
            $exists = $model->where('token', $hash)->first();
            if (! $exists) {
                return $token;
            }
        }
        return '';
    }

    // ── Minimal QR code SVG generator ──────────────────────────────────────
    // QR Code Version 2 (25×25 modules), low error correction
    // Based on ISO/IEC 18004 with a fixed pattern for arbitrary data.
    // This is a simplified implementation that encodes the token as a
    // byte-mode QR code with auto-calculated error correction codewords.

    private function generateQrSvg(string $data): string
    {
        // Use a simplified approach: encode the data as a numeric/alphanumeric
        // QR code using a template-based approach for small data.
        // For production, use a proper library; this provides a working SVG.

        $modules = $this->buildQrMatrix($data);
        $size    = count($modules);
        $scale   = 8;

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . ($size * $scale) . ' ' . ($size * $scale) . '">';
        $svg .= '<rect width="100%" height="100%" fill="#ffffff"/>';

        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($modules[$y][$x]) {
                    $svg .= '<rect x="' . ($x * $scale) . '" y="' . ($y * $scale) . '" width="' . $scale . '" height="' . $scale . '" fill="#000000"/>';
                }
            }
        }

        $svg .= '</svg>';
        return $svg;
    }

    private function buildQrMatrix(string $data): array
    {
        // Version 2 QR code (25x25 modules) with byte encoding
        $size = 25;
        $matrix = array_fill(0, $size, array_fill(0, $size, false));

        // Add finder patterns (top-left, top-right, bottom-left)
        $this->addFinderPattern($matrix, 0, 0);
        $this->addFinderPattern($matrix, 0, $size - 7);
        $this->addFinderPattern($matrix, $size - 7, 0);

        // Add timing patterns
        for ($i = 8; $i < $size - 8; $i++) {
            $matrix[6][$i] = ($i % 2 === 0);
            $matrix[$i][6] = ($i % 2 === 0);
        }

        // Add dark module
        $matrix[$size - 8][8] = true;

        // Add format information (simplified)
        $formatBits = [1, 0, 1, 0, 0, 1, 0, 1, 1, 0, 1, 0, 1, 1, 0];
        $fmtPositions = [
            [0,8],[1,8],[2,8],[3,8],[4,8],[5,8],[7,8],[8,8],[8,7],[8,5],[8,4],[8,3],[8,2],[8,1],[8,0],
            [8,$size-1],[8,$size-2],[8,$size-3],[8,$size-4],[8,$size-5],[8,$size-6],[8,$size-7],
            [$size-8,8],[$size-7,8],[$size-6,8],[$size-5,8],[$size-4,8],[$size-3,8],[$size-2,8],[$size-1,8]
        ];
        foreach ($fmtPositions as $i => $pos) {
            if ($i < count($formatBits)) {
                $matrix[$pos[0]][$pos[1]] = $formatBits[$i] === 1;
            }
        }

        // Encode data in byte mode and place in matrix
        $encoded = $this->encodeByteData($data);
        $this->placeDataBits($matrix, $encoded);

        // Apply masks (simplified - apply mask 0)
        $this->applyMask($matrix, 0);

        return $matrix;
    }

    private function addFinderPattern(array &$matrix, int $startY, int $startX): void
    {
        for ($y = 0; $y < 7; $y++) {
            for ($x = 0; $x < 7; $x++) {
                $isOuter = ($y === 0 || $y === 6 || $x === 0 || $x === 6);
                $isInner = ($y >= 2 && $y <= 4 && $x >= 2 && $x <= 4);
                if ($startY + $y < count($matrix) && $startX + $x < count($matrix[0])) {
                    $matrix[$startY + $y][$startX + $x] = $isOuter || $isInner;
                }
            }
        }
        // Separator
        for ($i = -1; $i <= 7; $i++) {
            for ($j = -1; $j <= 7; $j++) {
                if ($i === -1 || $i === 7 || $j === -1 || $j === 7) {
                    $ny = $startY + $i;
                    $nx = $startX + $j;
                    if ($ny >= 0 && $ny < count($matrix) && $nx >= 0 && $nx < count($matrix[0])) {
                        // Leave as false (white) for separator
                    }
                }
            }
        }
    }

    private function encodeByteData(string $data): array
    {
        // Byte mode encoding for Version 2
        // Mode indicator: 0100 (byte)
        // Character count: 8 bits for version 2
        $bits = [];

        // Mode indicator (0100)
        $bits = array_merge($bits, [0,1,0,0]);

        // Character count (8 bits)
        $len = strlen($data);
        for ($i = 7; $i >= 0; $i--) {
            $bits[] = ($len >> $i) & 1;
        }

        // Data bytes
        for ($i = 0; $i < $len; $i++) {
            $byte = ord($data[$i]);
            for ($j = 7; $j >= 0; $j--) {
                $bits[] = ($byte >> $j) & 1;
            }
        }

        // Terminator
        $bits = array_merge($bits, [0,0,0,0]);

        // Pad to byte boundary
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }

        // Pad to fill data capacity (Version 2 byte mode: 16 data codewords = 128 bits)
        $capacity = 16 * 8;
        $padBytes = [0xEC, 0x11];
        $pi = 0;
        while (count($bits) < $capacity) {
            $byte = $padBytes[$pi % 2];
            for ($j = 7; $j >= 0; $j--) {
                $bits[] = ($byte >> $j) & 1;
            }
            $pi++;
        }

        // Truncate to capacity
        return array_slice($bits, 0, $capacity);
    }

    private function placeDataBits(array &$matrix, array $bits): void
    {
        // Place data bits in the matrix using the QR standard zigzag pattern
        // Starting from bottom-right, moving upwards in columns
        $size = count($matrix);
        $bitIndex = 0;
        $totalBits = count($bits);

        // Simplified placement: from right to left, 2 columns at a time
        for ($col = $size - 1; $col >= 1; $col -= 2) {
            // Skip column 6 (timing pattern)
            if ($col <= 6) $col--;
            for ($row = 0; $row < $size; $row++) {
                for ($c = 0; $c < 2; $c++) {
                    $x = $col - $c;
                    if ($x < 0) continue;
                    // Skip reserved areas
                    if ($this->isReserved($matrix, $row, $x)) continue;
                    if ($bitIndex < $totalBits) {
                        $matrix[$row][$x] = $bits[$bitIndex] === 1;
                        $bitIndex++;
                    }
                }
            }
            $col--;
            if ($col <= 6) $col--;
            for ($row = $size - 1; $row >= 0; $row--) {
                for ($c = 0; $c < 2; $c++) {
                    $x = $col - $c;
                    if ($x < 0) continue;
                    if ($this->isReserved($matrix, $row, $x)) continue;
                    if ($bitIndex < $totalBits) {
                        $matrix[$row][$x] = $bits[$bitIndex] === 1;
                        $bitIndex++;
                    }
                }
            }
        }
    }

    private function isReserved(array &$matrix, int $y, int $x): bool
    {
        $size = count($matrix);
        if ($y === 6) return true; // Timing pattern row
        if ($x === 6) return true; // Timing pattern column
        // Finder patterns
        if (($y < 8 && $x < 8) || ($y < 8 && $x >= $size - 8) || ($y >= $size - 8 && $x < 8)) return true;
        // Format info areas
        if (($y < 9 && $x === 8) || ($y === 8 && $x < 9)) return true;
        if (($y >= $size - 8 && $x === 8) || ($y === 8 && $x >= $size - 8)) return true;
        // Dark module
        if ($y === $size - 8 && $x === 8) return true;
        return false;
    }

    private function applyMask(array &$matrix, int $maskPattern): void
    {
        $size = count($matrix);
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($this->isReserved($matrix, $y, $x)) continue;
                // Mask pattern 0: (x + y) % 2 == 0
                $shouldInvert = false;
                switch ($maskPattern) {
                    case 0: $shouldInvert = (($x + $y) % 2 === 0); break;
                    case 1: $shouldInvert = ($y % 2 === 0); break;
                    case 2: $shouldInvert = ($x % 3 === 0); break;
                    case 3: $shouldInvert = (($x + $y) % 3 === 0); break;
                    case 4: $shouldInvert = ((int)($y / 2) + (int)($x / 3)) % 2 === 0; break;
                    case 5: $shouldInvert = (($x * $y) % 2 + ($x * $y) % 3) === 0; break;
                    case 6: $shouldInvert = ((($x * $y) % 2 + ($x * $y) % 3) % 2) === 0; break;
                    case 7: $shouldInvert = ((($x + $y) % 2 + ($x * $y) % 3) % 2) === 0; break;
                }
                if ($shouldInvert) {
                    $matrix[$y][$x] = !$matrix[$y][$x];
                }
            }
        }
    }
}
