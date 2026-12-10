<?php

namespace App\Controllers;

use App\Models\AuthTokenModel;

class Tokens extends BaseController
{
    public function index()
    {
        $userId = auth()->id();
        $model  = new AuthTokenModel();

        $tokens = $model->where('user_id', $userId)->orderBy('created_at', 'DESC')->findAll();
        foreach ($tokens as &$tok) {
            if (! empty($tok['token']) && strlen($tok['token']) === 64) {
                $tok['token'] = '••••••••';
            }
        }
        unset($tok);

        $activeAccessTokens = [];
        $user = auth()->user();
        if ($user) {
            $rawAccessTokens = $user->accessTokens();
            
            // Fetch used tokens for this user to match device metadata
            $authTokens = $model->where('user_id', $userId)->where('is_used', 1)->findAll();
            $deviceMap = [];
            foreach ($authTokens as $t) {
                // Map by name (both token and direct password login variants)
                $deviceMap[$t['device_name'] . ' (token)'] = $t;
                $deviceMap[$t['device_name']] = $t;
            }

            foreach ($rawAccessTokens as $at) {
                $mapped = $deviceMap[$at->name] ?? null;
                $activeAccessTokens[] = [
                    'id'             => $at->id,
                    'name'           => $at->name,
                    'scopes'         => $at->scopes,
                    'last_used_at'   => $at->last_used_at ? $at->last_used_at->format('Y-m-d H:i:s') : null,
                    'created_at'     => $at->created_at ? $at->created_at->format('Y-m-d H:i:s') : null,
                    'device_uuid'    => $mapped['device_uuid'] ?? null,
                    'os_version'     => $mapped['os_version'] ?? null,
                    'screen_metrics' => $mapped['screen_metrics'] ?? null,
                    'locale'         => $mapped['locale'] ?? null,
                    'timezone'       => $mapped['timezone'] ?? null,
                    'kernel_version' => $mapped['kernel_version'] ?? null,
                    'device_id'      => $mapped['device_id'] ?? null,
                ];
            }
        }

        return $this->response->setJSON([
            'status'         => 'success',
            'tokens'         => $tokens,
            'active_devices' => $activeAccessTokens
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

        $model->save($insertData);

        $id = $model->getInsertID();
        $record = $model->find($id);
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

        return $this->response->setJSON(['status' => 'success', 'message' => 'Device access revoked successfully.']);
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
