<?= $this->extend('photos/settings/_layout') ?>

<?= $this->section('settings_content') ?>
<div class="card border-0 shadow-sm rounded-card p-4" style="background: var(--card-bg); color: var(--text-primary);">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
        <div>
            <h5 class="mb-1"><i class="bi bi-phone me-2 text-primary"></i>Mobile App Pairing &amp; Access Tokens</h5>
            <p class="text-muted small mb-0">Generate instant QR codes and tokens to pair and authenticate your Android mobile phone with your library.</p>
        </div>
        <button class="btn btn-primary rounded-pill px-4" id="btnGenerateToken">
            <i class="bi bi-plus-lg me-1"></i> Generate Token
        </button>
    </div>

    <!-- Generate form (hidden by default) -->
    <div id="tokenGenerateForm" class="d-none border rounded-3 p-3 mb-4 bg-light bg-opacity-25">
        <div class="row g-3 align-items-end">
            <div class="col-md-6">
                <label class="form-label small fw-bold">Description (optional)</label>
                <input type="text" id="tokenDescription" class="form-control" placeholder="e.g. My phone" maxlength="255">
            </div>
            <div class="col-md-auto">
                <button class="btn btn-success rounded-pill px-4" id="btnCreateToken">
                    <i class="bi bi-check-lg me-1"></i> Create
                </button>
                <button class="btn btn-outline-secondary rounded-pill px-3 ms-2" id="btnCancelToken">Cancel</button>
            </div>
            <div class="col-12">
                <label class="form-label small fw-bold d-block">Scopes / Permissions</label>
                <div class="d-flex flex-wrap gap-3">
                    <div class="form-check">
                        <input class="form-check-input token-scope-checkbox" type="checkbox" value="*" id="scopeAll" checked>
                        <label class="form-check-label small" for="scopeAll">Full Access (*)</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input token-scope-checkbox" type="checkbox" value="photos:read" id="scopePhotosRead" disabled>
                        <label class="form-check-label small" for="scopePhotosRead">Read Photos</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input token-scope-checkbox" type="checkbox" value="photos:write" id="scopePhotosWrite" disabled>
                        <label class="form-check-label small" for="scopePhotosWrite">Upload/Write Photos</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input token-scope-checkbox" type="checkbox" value="faces:write" id="scopeFacesWrite" disabled>
                        <label class="form-check-label small" for="scopeFacesWrite">Manage Faces</label>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- New token display (hidden by default) -->
    <div id="tokenNewDisplay" class="d-none border rounded-3 p-4 mb-4 text-center">
        <div id="tokenQrPendingState">
            <h6 class="fw-bold mb-2"><i class="bi bi-qr-code-scan text-primary me-1"></i> Scan QR Code in Chege Photos Android App</h6>
            <div class="d-flex justify-content-center align-items-center flex-wrap gap-2 mb-3">
                <span class="badge bg-primary bg-opacity-10 text-primary rounded-pill px-3 py-1" id="tokenQrWaitingBadge">
                    <span class="spinner-border spinner-border-sm me-1" style="width: 10px; height: 10px;"></span>
                    Waiting for phone to scan…
                </span>
                <span class="badge bg-secondary bg-opacity-25 text-body rounded-pill px-3 py-1 font-monospace" id="tokenQrCountdown">
                    Expires in 10:00
                </span>
            </div>
            <p class="text-muted small mb-3">
                Server URL encoded: <code id="tokenQrOriginDisplay" class="ms-1"></code>
            </p>
            <div id="tokenQrLocalhostWarning" class="alert alert-warning small py-2 px-3 d-none mx-auto mb-3" style="max-width: 520px;">
                <i class="bi bi-exclamation-triangle-fill me-1"></i>
                You opened this page via <strong>localhost</strong>. A physical phone cannot reach <code>localhost</code> — open this page using your computer's LAN IP (e.g. <code>http://192.168.x.x:11080</code>) or domain before generating a QR code.
            </div>
            <div id="tokenQrErrorAlert" class="alert alert-danger small py-2 px-3 d-none mx-auto mb-3" style="max-width: 520px;"></div>
            <div class="d-flex justify-content-center mb-3">
                <div id="tokenQrCode" class="p-2 bg-white rounded-3 shadow-sm"></div>
            </div>
            <div class="mb-2">
                <code id="tokenCodeDisplay" class="fs-4 fw-bold user-select-all"></code>
            </div>
            <p class="text-muted small mb-3">Shown once only. This page updates automatically the moment your device authenticates.</p>
            <button class="btn btn-outline-primary rounded-pill px-3 btn-sm" onclick="copyTokenToClipboard()">
                <i class="bi bi-clipboard me-1"></i> Copy Code
            </button>
            <button class="btn btn-outline-secondary rounded-pill px-3 btn-sm ms-2" onclick="closeQrPairingPanel()">
                <i class="bi bi-x me-1"></i> Close
            </button>
        </div>

        <div id="tokenQrSuccessState" class="d-none py-2">
            <div class="mb-2">
                <i class="bi bi-check-circle-fill text-success" style="font-size: 2.8rem;"></i>
            </div>
            <h5 class="fw-bold text-success mb-1">Device Successfully Authenticated!</h5>
            <p class="text-muted small mb-3" id="tokenQrSuccessDetails">Your Android device is now paired and listed below.</p>
            <button class="btn btn-success rounded-pill px-4 btn-sm" onclick="closeQrPairingPanel()">
                <i class="bi bi-check-lg me-1"></i> Done
            </button>
        </div>
    </div>

    <!-- Token list -->
    <div class="table-responsive mb-5">
        <table class="table table-hover align-middle mb-0" id="tokensTable">
            <thead class="table-theme-header">
                <tr>
                    <th>Pairing Token</th>
                    <th>Generated</th>
                    <th>Tested At</th>
                    <th>Session / Status</th>
                    <th>Auth Result</th>
                    <th>Device &amp; Brand</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody id="tokensTableBody">
                <tr><td colspan="7" class="text-center text-muted py-4">Loading pairing tokens...</td></tr>
            </tbody>
        </table>
    </div>

    <!-- Active Authenticated Devices Section -->
    <h5 class="mt-4 mb-3"><i class="bi bi-phone me-2"></i>Active Authenticated Devices</h5>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0" id="devicesTable">
            <thead class="table-theme-header">
                <tr>
                    <th>Device / Client</th>
                    <th>Scopes &amp; Permissions</th>
                    <th>First Linked</th>
                    <th>Last Active</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody id="devicesTableBody">
                <tr><td colspan="5" class="text-center text-muted py-4">Loading active devices...</td></tr>
            </tbody>
        </table>
    </div>

    <!-- Unified Token Details & Activity Modal -->
    <div class="modal fade" id="tokenDetailsModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
            <div class="modal-content border-0 shadow-lg" style="background: var(--card-bg); color: var(--text-primary); border-radius: 1rem;">
                <div class="modal-header border-bottom" style="border-color: var(--border-color) !important;">
                    <div class="d-flex align-items-center gap-2">
                        <div class="p-2 bg-primary bg-opacity-15 text-primary rounded-3">
                            <i class="bi bi-shield-lock fs-4"></i>
                        </div>
                        <div>
                            <h5 class="modal-title fw-bold mb-0" id="tokenDetailsTitle">Token Details &amp; Activity</h5>
                            <div class="small text-muted" id="tokenDetailsSubtitle">Pairing metadata, device specs, and live action history</div>
                        </div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <ul class="nav nav-pills nav-fill gap-2 mb-3" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active py-2 small fw-semibold" id="tabTokenOverviewBtn" data-bs-toggle="pill" data-bs-target="#tabTokenOverview" type="button" role="tab">
                                <i class="bi bi-info-circle me-1"></i> Overview &amp; Device Specs
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link py-2 small fw-semibold" id="tabTokenActivityBtn" data-bs-toggle="pill" data-bs-target="#tabTokenActivity" type="button" role="tab">
                                <i class="bi bi-clock-history me-1"></i> Activity Log
                                <span class="badge bg-secondary ms-1" id="tokenActivityCountBadge">0</span>
                            </button>
                        </li>
                    </ul>

                    <div class="tab-content">
                        <!-- Overview & Specs Tab -->
                        <div class="tab-pane fade show active" id="tabTokenOverview" role="tabpanel">
                            <div class="mb-3">
                                <div class="small text-uppercase fw-bold text-muted mb-1" style="font-size: 0.7rem; letter-spacing: 0.05em;">Granted Scopes &amp; Permissions</div>
                                <div id="tokenDetailsScopes" class="d-flex flex-wrap gap-1"></div>
                            </div>
                            <div class="table-responsive rounded-3 border" style="border-color: var(--border-color) !important;">
                                <table class="table table-striped align-middle mb-0 small" style="color: var(--text-primary);">
                                    <tbody id="tokenDetailsOverviewBody"></tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Activity Log Tab -->
                        <div class="tab-pane fade" id="tabTokenActivity" role="tabpanel">
                            <div class="d-flex flex-wrap gap-1 mb-3" id="tokenActivityFilterBar">
                                <button type="button" class="btn btn-xs btn-sm btn-primary rounded-pill px-3 activity-filter-btn active" data-filter="all">All</button>
                                <button type="button" class="btn btn-xs btn-sm btn-outline-secondary rounded-pill px-3 activity-filter-btn" data-filter="auth">Auth &amp; Logout</button>
                                <button type="button" class="btn btn-xs btn-sm btn-outline-secondary rounded-pill px-3 activity-filter-btn" data-filter="upload">Uploads</button>
                                <button type="button" class="btn btn-xs btn-sm btn-outline-secondary rounded-pill px-3 activity-filter-btn" data-filter="changes">Deletions &amp; Edits</button>
                            </div>
                            <div id="tokenActivityList" class="list-group list-group-flush">
                                <div class="text-center text-muted py-4 small">Loading activity…</div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-top d-flex justify-content-between" style="border-color: var(--border-color) !important;">
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3" id="btnCopyTokenDetails">
                            <i class="bi bi-clipboard me-1"></i> Copy Details
                        </button>
                        <button type="button" class="btn btn-sm btn-danger rounded-pill px-3 d-none" id="btnModalRevokeDevice">
                            <i class="bi bi-box-arrow-right me-1"></i> Log Out Device
                        </button>
                    </div>
                    <button type="button" class="btn btn-sm btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Device Specifications Modal -->
    <div class="modal fade" id="tokenDeviceSpecsModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content border-0 shadow-lg" style="background: var(--card-bg); color: var(--text-primary); border-radius: 1rem;">
                <div class="modal-header border-0 pb-0">
                    <div class="d-flex align-items-center gap-2">
                        <div class="p-2 bg-primary bg-opacity-10 text-primary rounded-3">
                            <i class="bi bi-cpu fs-4"></i>
                        </div>
                        <div>
                            <h5 class="modal-title fw-bold mb-0" id="tokenSpecsDeviceName">Device Specifications</h5>
                            <p class="text-muted small mb-0">Hardware telemetry and system identifiers</p>
                        </div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body pt-3">
                    <div class="table-responsive rounded-3 border" style="border-color: var(--border-color) !important;">
                        <table class="table table-striped align-middle mb-0 small" style="color: var(--text-primary);">
                            <tbody id="tokenDeviceSpecsTableBody">
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0 d-flex justify-content-between">
                    <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3" id="btnCopyTokenDeviceSpecs"><i class="bi bi-clipboard me-1"></i>Copy Telemetry</button>
                    <button type="button" class="btn btn-sm btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>
</div>
<?= $this->endSection() ?>

<?= $this->section('settings_scripts') ?>
<script src="<?= base_url('js/qrcode.min.js') ?>"></script>
<script>
    var activePairingTokenId = null;
    var activePairingExpiresAt = null;
    var pairingPollTimer = null;
    var pairingCountdownTimer = null;
    var _cachedTokens = [];
    var _cachedActivities = [];
    var _currentActivityFilter = 'all';

    function formatTimestamp(ts) {
        if (!ts) return '—';
        var d = new Date(String(ts).replace(' ', 'T'));
        if (isNaN(d.getTime())) return escapeHtml(String(ts));
        return escapeHtml(d.toLocaleString());
    }

    function renderScopeBadges(rawScopes) {
        var list = [];
        if (Array.isArray(rawScopes)) {
            list = rawScopes;
        } else if (typeof rawScopes === 'string' && rawScopes.trim() !== '') {
            try {
                var parsed = JSON.parse(rawScopes);
                if (Array.isArray(parsed)) list = parsed;
            } catch (e) {
                list = rawScopes.split(',').map(function(s) { return s.trim(); }).filter(Boolean);
            }
        }
        if (list.length === 0) {
            return '<span class="badge text-bg-secondary"><i class="bi bi-slash-circle me-1"></i>No Scopes</span>';
        }
        var map = {
            '*':            { label: 'Full Access',     cls: 'text-bg-primary', icon: 'bi-shield-check' },
            'photos:read':  { label: 'Read Photos',     cls: 'text-bg-info',    icon: 'bi-eye' },
            'photos:write': { label: 'Upload & Edit',   cls: 'text-bg-success', icon: 'bi-cloud-upload' },
            'faces:write':  { label: 'Manage Faces',    cls: 'text-bg-warning', icon: 'bi-people' }
        };
        return list.map(function(scope) {
            var meta = map[scope] || { label: scope, cls: 'text-bg-secondary', icon: 'bi-key' };
            return '<span class="badge ' + meta.cls + ' me-1 mb-1 fw-semibold" style="font-size: 0.75rem; padding: 0.35em 0.65em;">' +
                '<i class="bi ' + meta.icon + ' me-1"></i>' + escapeHtml(meta.label) +
                '</span>';
        }).join('');
    }

    function renderSessionStatusBadge(t) {
        var st = (t.session_status || '').toLowerCase();
        var logoutTs = t.logged_out_at ? '<div class="text-muted mt-1" style="font-size: 0.7rem;">' + formatTimestamp(t.logged_out_at) + '</div>' : '';
        if (st === 'active') {
            return '<span class="badge text-bg-success"><i class="bi bi-broadcast me-1"></i>Active Session</span>';
        }
        if (st === 'logged_out_web') {
            return '<span class="badge text-bg-warning"><i class="bi bi-box-arrow-right me-1"></i>Logged out via Web</span>' + logoutTs;
        }
        if (st === 'logged_out_android') {
            return '<span class="badge text-bg-secondary"><i class="bi bi-phone me-1"></i>Logged out via Android</span>' + logoutTs;
        }
        if (st.indexOf('logged_out_') === 0) {
            return '<span class="badge text-bg-secondary"><i class="bi bi-box-arrow-right me-1"></i>Logged out</span>' + logoutTs;
        }
        if (st === 'revoked') {
            return '<span class="badge text-bg-secondary"><i class="bi bi-slash-circle me-1"></i>Session Ended</span>' + logoutTs;
        }
        if (st === 'expired') {
            return '<span class="badge text-bg-warning"><i class="bi bi-clock-history me-1"></i>Expired (Unused)</span>';
        }
        if (st === 'failed') {
            return '<span class="badge text-bg-danger"><i class="bi bi-exclamation-octagon me-1"></i>Failed (Unused)</span>';
        }
        return '<span class="badge text-bg-info"><i class="bi bi-hourglass-split me-1"></i>Pending Scan</span>';
    }

    function renderActivityRows() {
        var list = _cachedActivities || [];
        var filtered = list.filter(function(item) {
            var a = (item.action || '').toUpperCase();
            if (_currentActivityFilter === 'auth') {
                return ['PAIRED', 'AUTH_FAILED', 'LOGGED_OUT_WEB', 'LOGGED_OUT_ANDROID'].indexOf(a) !== -1;
            }
            if (_currentActivityFilter === 'upload') {
                return a === 'UPLOADED';
            }
            if (_currentActivityFilter === 'changes') {
                return ['DELETED', 'RESTORED', 'ARCHIVED', 'UNARCHIVED', 'FAVORITED', 'UNFAVORITED', 'EMPTIED_TRASH'].indexOf(a) !== -1;
            }
            return true;
        });

        if (filtered.length === 0) {
            $('#tokenActivityList').html(
                '<div class="text-center text-muted py-4 small">' +
                '<i class="bi bi-inbox fs-3 d-block mb-2"></i>' +
                'No matching activity recorded for this token yet.' +
                '</div>'
            );
            return;
        }

        var actionMeta = {
            'PAIRED':             { label: 'Paired via QR',          cls: 'text-bg-success',   icon: 'bi-qr-code-scan' },
            'AUTH_FAILED':        { label: 'Auth Failed',            cls: 'text-bg-danger',    icon: 'bi-x-octagon' },
            'UPLOADED':           { label: 'Uploaded',               cls: 'text-bg-primary',   icon: 'bi-cloud-arrow-up' },
            'DELETED':            { label: 'Deleted',                cls: 'text-bg-danger',    icon: 'bi-trash' },
            'RESTORED':           { label: 'Restored',               cls: 'text-bg-info',      icon: 'bi-arrow-counterclockwise' },
            'ARCHIVED':           { label: 'Archived',               cls: 'text-bg-secondary', icon: 'bi-archive' },
            'UNARCHIVED':         { label: 'Unarchived',             cls: 'text-bg-secondary', icon: 'bi-archive' },
            'FAVORITED':          { label: 'Favorited',              cls: 'text-bg-warning',   icon: 'bi-heart-fill' },
            'UNFAVORITED':        { label: 'Unfavorited',            cls: 'text-bg-secondary', icon: 'bi-heart' },
            'EMPTIED_TRASH':      { label: 'Emptied Trash',          cls: 'text-bg-danger',    icon: 'bi-trash3' },
            'LOGGED_OUT_WEB':     { label: 'Logged out via Web',     cls: 'text-bg-warning',   icon: 'bi-box-arrow-right' },
            'LOGGED_OUT_ANDROID': { label: 'Logged out via Android', cls: 'text-bg-secondary', icon: 'bi-phone' }
        };

        var html = '';
        filtered.forEach(function(item) {
            var m = actionMeta[(item.action || '').toUpperCase()] || { label: item.action || 'Event', cls: 'text-bg-secondary', icon: 'bi-dot' };
            html += '<div class="list-group-item px-0 py-2 d-flex justify-content-between align-items-start gap-3 bg-transparent" style="border-color: var(--border-color) !important; color: var(--text-primary);">' +
                '<div>' +
                    '<span class="badge ' + m.cls + ' me-2"><i class="bi ' + m.icon + ' me-1"></i>' + escapeHtml(m.label) + '</span>' +
                    '<span class="small">' + escapeHtml(item.summary || '') + '</span>' +
                    (item.ip_address ? '<div class="text-muted font-monospace mt-1" style="font-size: 0.7rem;">IP: ' + escapeHtml(item.ip_address) + '</div>' : '') +
                '</div>' +
                '<div class="text-muted small text-nowrap">' + formatTimestamp(item.created_at) + '</div>' +
            '</div>';
        });
        $('#tokenActivityList').html(html);
    }

    function openTokenDetailsModal(tokenObj, defaultTab) {
        if (!tokenObj) return;
        var titleLabel = ((tokenObj.device_brand ? tokenObj.device_brand + ' ' : '') + (tokenObj.device_name || tokenObj.description || 'Pairing Token')).trim();
        $('#tokenDetailsTitle').text(titleLabel);
        $('#tokenDetailsSubtitle').html(renderSessionStatusBadge(tokenObj));
        $('#tokenDetailsScopes').html(renderScopeBadges(tokenObj.scopes_list || tokenObj.scopes));

        var logoutInfo = '—';
        if (tokenObj.logged_out_at) {
            var srcLabel = tokenObj.logout_source === 'web'
                ? 'WebApp'
                : (tokenObj.logout_source === 'android' ? 'Android App' : (tokenObj.logout_source || 'System'));
            logoutInfo = formatTimestamp(tokenObj.logged_out_at) + ' (' + escapeHtml(srcLabel) + ')';
        }

        var rows = [
            { icon: 'bi-card-text text-muted',      label: 'Description / Label', val: escapeHtml(tokenObj.description || '—') },
            { icon: 'bi-calendar-plus text-primary', label: 'Token Generated',     val: formatTimestamp(tokenObj.created_at) },
            { icon: 'bi-hourglass-bottom text-warning', label: 'Pairing Expires',  val: formatTimestamp(tokenObj.expires_at) },
            { icon: 'bi-activity text-info',        label: 'Last Tested At',       val: formatTimestamp(tokenObj.last_tested_at || tokenObj.used_at) + ' (' + Number(tokenObj.attempt_count || 0) + ' attempt' + (Number(tokenObj.attempt_count || 0) === 1 ? '' : 's') + ')' },
            { icon: 'bi-check2-circle text-success', label: 'Paired / Used At',    val: formatTimestamp(tokenObj.used_at) },
            { icon: 'bi-box-arrow-right text-warning', label: 'Logged Out At',     val: logoutInfo },
            { icon: 'bi-shield-exclamation text-danger', label: 'Last Auth Error', val: tokenObj.last_error ? '<span class="text-danger">' + escapeHtml(tokenObj.last_error) + '</span>' : 'None' },
            { icon: 'bi-tag text-info',             label: 'Device Brand',         val: escapeHtml(tokenObj.device_brand || '—') },
            { icon: 'bi-phone text-primary',        label: 'Device Model / Name',  val: escapeHtml(tokenObj.device_name || '—') },
            { icon: 'bi-android2 text-success',     label: 'Operating System',     val: escapeHtml(tokenObj.os_version || '—') },
            { icon: 'bi-aspect-ratio text-info',    label: 'Screen Metrics',       val: escapeHtml(tokenObj.screen_metrics || '—') },
            { icon: 'bi-cpu text-warning',          label: 'Kernel / Arch',        val: escapeHtml(tokenObj.kernel_version || '—') },
            { icon: 'bi-translate text-secondary',  label: 'Locale / Timezone',    val: escapeHtml(((tokenObj.locale || '—') + ' · ' + (tokenObj.timezone || '—'))) },
            { icon: 'bi-fingerprint text-danger',   label: 'Device UUID',          val: tokenObj.device_uuid ? '<code>' + escapeHtml(tokenObj.device_uuid) + '</code>' : '—' },
            { icon: 'bi-fingerprint text-danger',   label: 'Device ID',            val: tokenObj.device_id ? '<code>' + escapeHtml(tokenObj.device_id) + '</code>' : '—' }
        ];

        var bodyHtml = '';
        rows.forEach(function(item) {
            bodyHtml += '<tr style="border-color: var(--border-color) !important;">' +
                '<th class="text-muted fw-semibold" style="width: 34%;"><i class="bi ' + item.icon + ' me-2"></i>' + item.label + '</th>' +
                '<td class="text-break">' + item.val + '</td>' +
            '</tr>';
        });
        $('#tokenDetailsOverviewBody').html(bodyHtml);

        // Configure remote Log Out button inside modal if session is still live
        if (tokenObj.is_session_live && tokenObj.access_token_id) {
            $('#btnModalRevokeDevice')
                .removeClass('d-none')
                .off('click')
                .on('click', function() {
                    revokeDevice(Number(tokenObj.access_token_id), function() {
                        var modalInst = bootstrap.Modal.getInstance(document.getElementById('tokenDetailsModal'));
                        if (modalInst) modalInst.hide();
                    });
                });
        } else {
            $('#btnModalRevokeDevice').addClass('d-none').off('click');
        }

        // Load activity timeline via AJAX
        _cachedActivities = [];
        _currentActivityFilter = 'all';
        $('.activity-filter-btn').removeClass('btn-primary active').addClass('btn-outline-secondary');
        $('.activity-filter-btn[data-filter="all"]').removeClass('btn-outline-secondary').addClass('btn-primary active');
        $('#tokenActivityCountBadge').text(Number(tokenObj.activity_count || 0));
        $('#tokenActivityList').html('<div class="text-center text-muted py-4 small"><span class="spinner-border spinner-border-sm me-1"></span> Loading activity…</div>');

        var activityUrl = tokenObj._byAccessToken
            ? (BASE_URL + 'settings/tokens/activity/' + Number(tokenObj.access_token_id) + '?by=access_token')
            : (BASE_URL + 'settings/tokens/activity/' + Number(tokenObj.id));

        $.get(activityUrl, function(res) {
            if (res && res.status === 'success') {
                _cachedActivities = res.activities || [];
                $('#tokenActivityCountBadge').text(_cachedActivities.length);
                renderActivityRows();
            } else {
                $('#tokenActivityList').html('<div class="text-center text-danger py-4 small">Could not load activity log.</div>');
            }
        }).fail(function() {
            $('#tokenActivityList').html('<div class="text-center text-danger py-4 small">Could not load activity log.</div>');
        });

        var targetTabBtn = defaultTab === 'activity'
            ? document.getElementById('tabTokenActivityBtn')
            : document.getElementById('tabTokenOverviewBtn');
        if (targetTabBtn) {
            bootstrap.Tab.getOrCreateInstance(targetTabBtn).show();
        }
        bootstrap.Modal.getOrCreateInstance(document.getElementById('tokenDetailsModal')).show();
    }

    function stopPairingWatchers() {
        if (pairingPollTimer) {
            clearInterval(pairingPollTimer);
            pairingPollTimer = null;
        }
        if (pairingCountdownTimer) {
            clearInterval(pairingCountdownTimer);
            pairingCountdownTimer = null;
        }
    }

    function closeQrPairingPanel() {
        stopPairingWatchers();
        activePairingTokenId = null;
        activePairingExpiresAt = null;
        $('#tokenNewDisplay').addClass('d-none');
    }

    function startPairingWatcher(tokenId, expiresAtStr) {
        stopPairingWatchers();
        activePairingTokenId = Number(tokenId);
        activePairingExpiresAt = expiresAtStr ? new Date(String(expiresAtStr).replace(' ', 'T')).getTime() : (Date.now() + 600000);

        $('#tokenQrPendingState').removeClass('d-none');
        $('#tokenQrSuccessState').addClass('d-none');
        $('#tokenQrErrorAlert').addClass('d-none').text('');

        var updateCountdown = function() {
            var remainingSec = Math.max(0, Math.floor((activePairingExpiresAt - Date.now()) / 1000));
            var mins = Math.floor(remainingSec / 60);
            var secs = remainingSec % 60;
            var formatted = mins + ':' + (secs < 10 ? '0' : '') + secs;
            if (remainingSec <= 0) {
                $('#tokenQrCountdown').text('Expired').removeClass('bg-secondary').addClass('bg-danger text-white');
                $('#tokenQrWaitingBadge').html('<i class="bi bi-clock-history me-1"></i> Pairing QR Expired').removeClass('bg-primary text-primary').addClass('bg-danger text-danger');
                stopPairingWatchers();
                loadTokens();
            } else {
                $('#tokenQrCountdown').text('Expires in ' + formatted);
            }
        };

        updateCountdown();
        pairingCountdownTimer = setInterval(updateCountdown, 1000);

        // Poll every 2 seconds while QR panel is open and tab is visible
        pairingPollTimer = setInterval(function() {
            if (document.hidden || !activePairingTokenId) return;
            loadTokens();
        }, 2000);
    }

    function copyTokenToClipboard() {
        var text = document.getElementById('tokenCodeDisplay').textContent;
        navigator.clipboard.writeText(text).then(function() {
            showToast('Token copied to clipboard!', 'success');
        });
    }

    function loadTokens() {
        $.get(BASE_URL + 'settings/tokens', function(res) {
            if (res.status !== 'success') return;
            _cachedTokens = res.tokens || [];
            var html = '';
            if (_cachedTokens.length === 0) {
                html = '<tr><td colspan="7" class="text-center text-muted py-4">No pairing tokens generated yet.</td></tr>';
            } else {
                _cachedTokens.forEach(function(t, tIdx) {
                    var isUsed = Number(t.is_used) === 1;
                    var isExpired = Boolean(t.is_expired);
                    var lastStatus = (t.last_status || (isUsed ? 'success' : (isExpired ? 'expired' : 'pending'))).toLowerCase();

                    // Check if the currently displayed QR token was just authenticated or failed
                    if (activePairingTokenId && Number(t.id) === activePairingTokenId) {
                        if (isUsed && lastStatus === 'success') {
                            stopPairingWatchers();
                            var devLabel = ((t.device_brand ? t.device_brand + ' ' : '') + (t.device_name || 'Android Device')).trim();
                            $('#tokenQrPendingState').addClass('d-none');
                            $('#tokenQrSuccessDetails').html(
                                'Paired with <strong>' + escapeHtml(devLabel) + '</strong> at ' + formatTimestamp(t.last_tested_at || t.used_at) + '.'
                            );
                            $('#tokenQrSuccessState').removeClass('d-none');
                            showToast('Paired with ' + devLabel + '!', 'success');
                            activePairingTokenId = null;
                        } else if (lastStatus === 'failed') {
                            $('#tokenQrErrorAlert')
                                .removeClass('d-none')
                                .html('<i class="bi bi-x-circle-fill me-1"></i>Last attempt failed: ' + escapeHtml(t.last_error || 'Authentication failed'));
                        }
                    }

                    // 1. Token + Description + High-Contrast Scopes
                    var tokenCell = '<code>' + escapeHtml(t.token) + '</code>' +
                        (t.description ? '<div class="small text-muted">' + escapeHtml(t.description) + '</div>' : '') +
                        '<div class="mt-1">' + renderScopeBadges(t.scopes_list || t.scopes) + '</div>';

                    // 2. Generated timestamp
                    var generatedCell = '<div class="small">' + formatTimestamp(t.created_at) + '</div>';

                    // 3. Tested At timestamp + attempt count
                    var attempts = Number(t.attempt_count || 0);
                    var testedCell = '<div class="small">' + formatTimestamp(t.last_tested_at || t.used_at) + '</div>' +
                        (attempts > 0 ? '<div class="text-muted" style="font-size: 0.72rem;">' + attempts + ' attempt' + (attempts === 1 ? '' : 's') + '</div>' : '');

                    // 4. Unified Session / Logout Status badge
                    var statusCell = renderSessionStatusBadge(t);

                    // 5. Auth Result badge (Success / Failed / Pending)
                    var resultBadge = '';
                    if (lastStatus === 'success') {
                        resultBadge = '<span class="badge text-bg-success"><i class="bi bi-check-circle-fill me-1"></i>Success</span>';
                    } else if (lastStatus === 'failed') {
                        resultBadge = '<span class="badge text-bg-danger"><i class="bi bi-x-circle-fill me-1"></i>Failed</span>';
                    } else if (isExpired) {
                        resultBadge = '<span class="badge text-bg-secondary">Not Tested</span>';
                    } else {
                        resultBadge = '<span class="badge text-bg-info">Pending</span>';
                    }
                    if (t.last_error) {
                        resultBadge += '<div class="text-danger mt-1" style="font-size: 0.72rem;">' + escapeHtml(t.last_error) + '</div>';
                    }

                    // 6. Device Name & Brand
                    var deviceCell = '—';
                    if (t.device_name || t.device_brand) {
                        var brandHtml = t.device_brand
                            ? '<span class="badge bg-dark border border-secondary text-light me-1">' + escapeHtml(t.device_brand) + '</span>'
                            : '';
                        var nameHtml = t.device_name ? '<span class="fw-semibold">' + escapeHtml(t.device_name) + '</span>' : '';
                        var idHtml = t.device_id ? '<div class="text-muted font-monospace" style="font-size: 0.7rem;">' + escapeHtml(String(t.device_id).slice(0, 12)) + '…</div>' : '';
                        deviceCell = '<div>' + brandHtml + nameHtml + '</div>' + idHtml;
                    }

                    // 7. Actions: Details/Activity modal + Log Out (if active) or Delete (if unused)
                    var actCount = Number(t.activity_count || 0);
                    var actionsHtml = '<div class="btn-group btn-group-sm">' +
                        '<button type="button" class="btn btn-outline-primary btn-token-details" data-index="' + Number(tIdx) + '" title="View details &amp; activity">' +
                            '<i class="bi bi-info-circle me-1"></i>Details' +
                            (actCount > 0 ? ' <span class="badge bg-primary rounded-pill ms-1">' + actCount + '</span>' : '') +
                        '</button>';
                    if (t.is_session_live && t.access_token_id) {
                        actionsHtml += '<button type="button" class="btn btn-outline-danger" onclick="revokeDevice(' + Number(t.access_token_id) + ')" title="Log out this device"><i class="bi bi-box-arrow-right"></i></button>';
                    } else if (!isUsed) {
                        actionsHtml += '<button type="button" class="btn btn-outline-danger" onclick="revokeToken(' + Number(t.id) + ')" title="Revoke pairing code"><i class="bi bi-trash"></i></button>';
                    }
                    actionsHtml += '</div>';

                    html += '<tr>' +
                        '<td>' + tokenCell + '</td>' +
                        '<td>' + generatedCell + '</td>' +
                        '<td>' + testedCell + '</td>' +
                        '<td>' + statusCell + '</td>' +
                        '<td>' + resultBadge + '</td>' +
                        '<td class="small">' + deviceCell + '</td>' +
                        '<td>' + actionsHtml + '</td>' +
                        '</tr>';
                });
            }
            $('#tokensTableBody').html(html);

            // Populate active devices
            window._cachedActiveDevices = res.active_devices || [];
            var devHtml = '';
            if (!res.active_devices || res.active_devices.length === 0) {
                devHtml = '<tr><td colspan="5" class="text-center text-muted py-4">No active linked devices found.</td></tr>';
            } else {
                res.active_devices.forEach(function(d, idx) {
                    var scopesList = renderScopeBadges(d.scopes);
                    var lastActive = d.last_used_at ? formatTimestamp(d.last_used_at) : 'Just now';
                    var firstLinked = d.created_at ? formatTimestamp(d.created_at) : '—';
                    var brandBadge = d.device_brand
                        ? '<span class="badge bg-dark border border-secondary text-light me-1">' + escapeHtml(d.device_brand) + '</span>'
                        : '';
                    var devActCount = Number(d.activity_count || 0);
                    
                    var actions = '<div class="btn-group btn-group-sm">' +
                        '<button type="button" class="btn btn-outline-info btn-device-activity" data-index="' + Number(idx) + '" title="View token activity timeline">' +
                            '<i class="bi bi-clock-history me-1"></i>Activity' +
                            (devActCount > 0 ? ' <span class="badge bg-info text-dark rounded-pill ms-1">' + devActCount + '</span>' : '') +
                        '</button>' +
                        '<button type="button" class="btn btn-outline-primary btn-specs-device" data-index="' + Number(idx) + '" title="View Device Specs"><i class="bi bi-cpu me-1"></i>Specs</button>' +
                        '<button type="button" class="btn btn-outline-danger" onclick="revokeDevice(' + Number(d.id) + ')" title="Log out / Revoke device"><i class="bi bi-box-arrow-right me-1"></i>Log Out</button>' +
                        '</div>';
                    
                    devHtml += '<tr>' +
                        '<td><div class="fw-bold"><i class="bi bi-phone text-success me-1"></i>' + brandBadge + escapeHtml(d.device_name || d.name) + '</div><span class="badge bg-secondary text-white font-monospace mt-1">' + (d.os_version ? escapeHtml(d.os_version) : 'Web App') + '</span></td>' +
                        '<td>' + scopesList + '</td>' +
                        '<td class="small">' + firstLinked + '</td>' +
                        '<td class="small">' + lastActive + '</td>' +
                        '<td>' + actions + '</td>' +
                        '</tr>';
                });
            }
            $('#devicesTableBody').html(devHtml);
        });
    }

    $(document).on('click', '.btn-token-details', function() {
        var idx = Number($(this).data('index'));
        var tok = (_cachedTokens || [])[idx];
        openTokenDetailsModal(tok, 'overview');
    });

    $(document).on('click', '.btn-device-activity', function() {
        var idx = Number($(this).data('index'));
        var d = (window._cachedActiveDevices || [])[idx];
        if (!d) return;
        // Prefer full linked pairing token object if present, otherwise synthesize from active device
        var matched = (_cachedTokens || []).find(function(t) {
            return d.auth_token_id && Number(t.id) === Number(d.auth_token_id);
        });
        if (matched) {
            openTokenDetailsModal(matched, 'activity');
        } else {
            openTokenDetailsModal({
                id: d.id,
                access_token_id: d.id,
                _byAccessToken: true,
                is_session_live: true,
                session_status: 'active',
                device_name: d.device_name || d.name,
                device_brand: d.device_brand,
                scopes_list: d.scopes,
                created_at: d.created_at,
                used_at: d.created_at,
                last_tested_at: d.last_used_at,
                os_version: d.os_version,
                screen_metrics: d.screen_metrics,
                kernel_version: d.kernel_version,
                locale: d.locale,
                timezone: d.timezone,
                device_uuid: d.device_uuid,
                device_id: d.device_id,
                activity_count: d.activity_count || 0
            }, 'activity');
        }
    });

    $(document).on('click', '.activity-filter-btn', function() {
        _currentActivityFilter = $(this).data('filter') || 'all';
        $('.activity-filter-btn').removeClass('btn-primary active').addClass('btn-outline-secondary');
        $(this).removeClass('btn-outline-secondary').addClass('btn-primary active');
        renderActivityRows();
    });

    $(document).on('click', '#btnCopyTokenDetails', function() {
        var text = $('#tokenDetailsTitle').text().trim() + '\n';
        $('#tokenDetailsOverviewBody tr').each(function() {
            text += $(this).find('th').text().trim() + ': ' + $(this).find('td').text().trim() + '\n';
        });
        navigator.clipboard.writeText(text).then(function() {
            showToast('Token details copied to clipboard!', 'success');
        });
    });

    $(document).on('click', '.btn-specs-device', function() {
        var idx = $(this).data('index');
        var d = (window._cachedActiveDevices || [])[idx] || {};
        $('#tokenSpecsDeviceName').text(d.name || 'Device Specifications');
        
        var rows = [
            { icon: 'bi-tag text-info', label: 'Device Brand', val: escapeHtml(d.device_brand || 'N/A') },
            { icon: 'bi-phone text-primary', label: 'Device Model / Name', val: escapeHtml(d.device_name || d.name || 'N/A') },
            { icon: 'bi-android2 text-success', label: 'Operating System', val: (d.os_version ? escapeHtml(d.os_version) : 'Web App') },
            { icon: 'bi-aspect-ratio text-info', label: 'Screen Metrics', val: escapeHtml(d.screen_metrics || 'N/A (Browser Client)') },
            { icon: 'bi-cpu text-warning', label: 'Kernel / Architecture', val: escapeHtml(d.kernel_version || 'N/A') },
            { icon: 'bi-translate text-secondary', label: 'System Locale', val: escapeHtml(d.locale || 'N/A') },
            { icon: 'bi-clock-history text-secondary', label: 'Timezone', val: escapeHtml(d.timezone || 'N/A') },
            { icon: 'bi-fingerprint text-danger', label: 'Device UUID', val: d.device_uuid ? '<code>' + escapeHtml(d.device_uuid) + '</code>' : 'N/A' },
            { icon: 'bi-fingerprint text-danger', label: 'Device ID', val: d.device_id ? '<code>' + escapeHtml(d.device_id) + '</code>' : 'N/A' },
            { icon: 'bi-calendar-plus text-primary', label: 'Linked On', val: d.created_at ? escapeHtml(new Date(d.created_at).toLocaleString()) : 'N/A' },
            { icon: 'bi-activity text-success', label: 'Last Active', val: d.last_used_at ? escapeHtml(new Date(d.last_used_at).toLocaleString()) : 'Active' }
        ];

        var tbodyHtml = '';
        rows.forEach(function(item) {
            tbodyHtml += '<tr style="border-color: var(--border-color) !important;">' +
                '<th class="text-muted fw-semibold" style="width: 35%;"><i class="bi ' + item.icon + ' me-2"></i>' + item.label + '</th>' +
                '<td class="font-monospace text-break">' + item.val + '</td>' +
                '</tr>';
        });
        $('#tokenDeviceSpecsTableBody').html(tbodyHtml);
        var modal = new bootstrap.Modal(document.getElementById('tokenDeviceSpecsModal'));
        modal.show();
    });

    $(document).on('click', '#btnCopyTokenDeviceSpecs', function () {
        var text = '';
        $('#tokenDeviceSpecsTableBody tr').each(function () {
            var label = $(this).find('th').text().trim();
            var val = $(this).find('td').text().trim();
            text += label + ': ' + val + '\n';
        });
        navigator.clipboard.writeText(text).then(function () {
            showToast('Device telemetry copied to clipboard!', 'success');
        });
    });

    function revokeToken(id) {
        if (!confirm('Revoke this pairing token? This will prevent it from being used to pair new devices.')) return;
        $.post(BASE_URL + 'settings/tokens/revoke', { id: id }, function(res) {
            if (res.status === 'success') {
                showToast(res.message, 'success');
                loadTokens();
            } else {
                showToast(res.message, 'danger');
            }
        });
    }

    function revokeDevice(id, onSuccess) {
        if (!confirm('Log out and revoke access for this device? It will be instantly disconnected and forced to scan a new QR code.')) return;
        $.post(BASE_URL + 'settings/tokens/revoke-device', { id: id }, function(res) {
            if (res.status === 'success') {
                showToast(res.message, 'success');
                if (typeof onSuccess === 'function') onSuccess();
                loadTokens();
            } else {
                showToast(res.message, 'danger');
            }
        });
    }

    document.addEventListener('DOMContentLoaded', function() {
        loadTokens();

        // Tokens tab: Generate
        $('#btnGenerateToken').on('click', function () {
            $('#tokenGenerateForm').removeClass('d-none');
            $('#tokenDescription').focus();
        });
        $('#btnCancelToken').on('click', function () {
            $('#tokenGenerateForm').addClass('d-none');
        });
        // Toggle scopes based on Full Access checkbox
        $('#scopeAll').on('change', function () {
            var isChecked = $(this).is(':checked');
            $('.token-scope-checkbox').not('#scopeAll').prop('disabled', isChecked);
            if (isChecked) {
                $('.token-scope-checkbox').not('#scopeAll').prop('checked', false);
            }
        });

        $('#btnCreateToken').on('click', function () {
            var $btn = $(this).prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> Creating...');
            var desc = $('#tokenDescription').val();
            
            var selectedScopes = [];
            $('.token-scope-checkbox:checked').each(function() {
                selectedScopes.push($(this).val());
            });
            if (selectedScopes.length === 0) {
                selectedScopes.push('*');
            }

            $.post(BASE_URL + 'settings/tokens/generate', { description: desc, scopes: selectedScopes }, function (res) {
                if (res.status === 'success') {
                    var token = res.token;
                    $('#tokenGenerateForm').addClass('d-none');
                    $('#tokenDescription').val('');
                    // Reset checkboxes to default
                    $('#scopeAll').prop('checked', true);
                    $('.token-scope-checkbox').not('#scopeAll').prop('disabled', true).prop('checked', false);

                    $('#tokenCodeDisplay').text(token.token);
                    $('#tokenQrOriginDisplay').text(window.location.origin);
                    var isLocalhost = ['localhost', '127.0.0.1', '::1', '[::1]'].indexOf(window.location.hostname.toLowerCase()) !== -1;
                    $('#tokenQrLocalhostWarning').toggleClass('d-none', !isLocalhost);
                    $('#tokenQrCode').empty();
                    var qrPayload = JSON.stringify({
                        url: window.location.origin,
                        token: token.token
                    });
                    new QRCode(document.getElementById('tokenQrCode'), {
                        text: qrPayload,
                        width: 200,
                        height: 200,
                        colorDark: '#000000',
                        colorLight: '#ffffff',
                        correctLevel: QRCode.CorrectLevel.M
                    });
                    $('#tokenNewDisplay').removeClass('d-none');
                    startPairingWatcher(token.id, token.expires_at);
                    loadTokens();
                } else {
                    showToast(res.message, 'danger');
                }
            }).fail(function () {
                showToast('Failed to generate token.', 'danger');
            }).always(function () {
                $btn.prop('disabled', false).html('<i class="bi bi-check-lg me-1"></i> Create');
            });
        });
    });
</script>
<?= $this->endSection() ?>
