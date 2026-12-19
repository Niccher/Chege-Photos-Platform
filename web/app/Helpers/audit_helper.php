<?php

if (! function_exists('log_security_action')) {
    /**
     * Log a security auditing event in the database.
     *
     * @param string      $action
     * @param string      $status  'SUCCESS' or 'FAILURE'
     * @param array|null  $details
     * @param int|null    $userId
     * @return void
     */
    function log_security_action(string $action, string $status, ?array $details = null, ?int $userId = null): void
    {
        try {
            $db = \Config\Database::connect();
            $request = \Config\Services::request();

            $ip = $request->getIPAddress();
            $agent = $request->getUserAgent()->getAgentString();

            // Default to current authenticated user if not provided
            $finalUserId = $userId ?: (auth()->id() ?: null);

            $db->table('sys_security_logs')->insert([
                'user_id'    => $finalUserId,
                'action'     => strtoupper($action),
                'ip_address' => $ip,
                'user_agent' => $agent,
                'status'     => strtoupper($status),
                'details'    => $details ? json_encode($details) : null,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            log_message('error', '[Audit Logger Exception] ' . $e->getMessage());
        }
    }
}

if (! function_exists('resolve_current_bearer_token_context')) {
    /**
     * Resolves the active Shield Bearer token (`access_token_id`) and matching pairing row
     * (`auth_token_id`) for the current HTTP request. Returns null for Web session requests.
     *
     * @return array{user_id: int, access_token_id: int, auth_token_id: ?int}|null
     */
    function resolve_current_bearer_token_context(): ?array
    {
        try {
            $request    = \Config\Services::request();
            $authHeader = $request->getHeaderLine('Authorization');
            if ($authHeader === '' || ! str_starts_with($authHeader, 'Bearer ')) {
                return null;
            }

            $rawToken = trim(substr($authHeader, 7));
            if ($rawToken === '') {
                return null;
            }

            $db        = \Config\Database::connect();
            $tokenHash = hash('sha256', $rawToken);
            $identity  = $db->table('auth_identities')
                ->select('id, user_id')
                ->where('type', 'access_token')
                ->where('secret', $tokenHash)
                ->get()
                ->getRowArray();

            if (! $identity) {
                return null;
            }

            $accessTokenId = (int) $identity['id'];
            $userId        = (int) $identity['user_id'];
            $authTokenId   = null;

            if ($db->tableExists('tbl_auth_tokens')) {
                if ($db->fieldExists('access_token_id', 'tbl_auth_tokens')) {
                    $row = $db->table('tbl_auth_tokens')
                        ->select('id')
                        ->where('user_id', $userId)
                        ->where('access_token_id', $accessTokenId)
                        ->orderBy('id', 'DESC')
                        ->get()
                        ->getRowArray();
                    if ($row) {
                        $authTokenId = (int) $row['id'];
                    }
                }
                if ($authTokenId === null) {
                    $deviceUuid = trim($request->getHeaderLine('X-Device-UUID'));
                    if ($deviceUuid !== '') {
                        $row = $db->table('tbl_auth_tokens')
                            ->select('id')
                            ->where('user_id', $userId)
                            ->where('device_uuid', $deviceUuid)
                            ->orderBy('id', 'DESC')
                            ->get()
                            ->getRowArray();
                        if ($row) {
                            $authTokenId = (int) $row['id'];
                        }
                    }
                }
            }

            return [
                'user_id'         => $userId,
                'access_token_id' => $accessTokenId,
                'auth_token_id'   => $authTokenId,
            ];
        } catch (\Throwable $e) {
            log_message('debug', '[Token Context Exception] ' . $e->getMessage());
            return null;
        }
    }
}

if (! function_exists('log_token_activity')) {
    /**
     * Records an auditable event in `tbl_token_activity`.
     * When `$authTokenId` and `$accessTokenId` are omitted, only logs if the current
     * request is authenticated via a mobile Bearer token.
     */
    function log_token_activity(
        string $action,
        string $summary,
        ?int $userId = null,
        ?int $authTokenId = null,
        ?int $accessTokenId = null
    ): void {
        try {
            $db = \Config\Database::connect();
            if (! $db->tableExists('tbl_token_activity')) {
                return;
            }

            if ($authTokenId === null && $accessTokenId === null) {
                $ctx = resolve_current_bearer_token_context();
                if ($ctx === null) {
                    return; // Normal browser session action — do not attribute to a mobile token
                }
                $userId        = $userId ?: $ctx['user_id'];
                $accessTokenId = $ctx['access_token_id'];
                $authTokenId   = $ctx['auth_token_id'];
            }

            $finalUserId = $userId ?: (auth()->id() ?: null);
            if (! $finalUserId) {
                return;
            }

            $request = \Config\Services::request();
            $db->table('tbl_token_activity')->insert([
                'user_id'         => (int) $finalUserId,
                'auth_token_id'   => $authTokenId,
                'access_token_id' => $accessTokenId,
                'action'          => substr(strtoupper($action), 0, 40),
                'summary'         => substr($summary, 0, 255),
                'ip_address'      => substr((string) $request->getIPAddress(), 0, 45),
                'created_at'      => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            log_message('debug', '[Token Activity Exception] ' . $e->getMessage());
        }
    }
}
