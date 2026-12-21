<?php 

use Symfony\Component\Yaml\Yaml;

/**
 * applecare class
 *
 * @package munkireport
 * @author gmarnin
 **/
class Applecare_controller extends Module_controller
{

    private $applecareHelper = null;

    public function __construct()
    {
        $this->module_path = dirname(__FILE__);
    }

    /**
     * @return \munkireport\module\applecare\Applecare_helper
     */
    private function helper()
    {
        if ($this->applecareHelper === null) {
            require_once __DIR__ . '/lib/applecare_helper.php';
            $this->applecareHelper = new \munkireport\module\applecare\Applecare_helper();
        }
        return $this->applecareHelper;
    }

    /**
     * @param string $path
     * @return string
     */
    private function normalizePath($path)
    {
        $path = str_replace('\\', '/', $path);
        return preg_replace('#/+#', '/', $path);
    }

    /**
     * Flat reseller ID → name map for listing formatters.
     * Any logged-in user (not global-only): non-admins need names on listings.
     * Paths/status stay on get_admin_data (global).
     */
    public function get_reseller_config()
    {
        if (! $this->authorized()) {
            return $this->jsonError('Not authorized', 403);
        }

        jsonView((object) $this->helper()->getResellerConfigMap());
    }

    /**
     * Admin page entrypoint
     */
    public function applecare_admin()
    {
        if (! $this->authorized('global')) {
            http_response_code(403);
            die('<html><head><title>403 Forbidden</title></head><body><h1>Forbidden</h1><p>Admin access required.</p></body></html>');
        }
        $obj = new View();
        $obj->view('applecare_admin', [], $this->module_path.'/views/');
    }

    /**
     * One-time nonce for the fleet sync GET. EventSource cannot send the CSRF header.
     */
    public function sync_nonce()
    {
        if (! $this->authorized('global')) {
            return $this->jsonError('Not authorized - admin access required', 403);
        }

        $nonce = bin2hex(random_bytes(16));
        $_SESSION['applecare_sync_nonce'] = $nonce;
        $_SESSION['applecare_sync_nonce_at'] = time();
        jsonView(array('nonce' => $nonce));
    }

    /**
     * @return bool
     */
    private function consumeSyncNonce()
    {
        $nonce = isset($_GET['nonce']) ? (string) $_GET['nonce'] : '';
        $stored = isset($_SESSION['applecare_sync_nonce']) ? (string) $_SESSION['applecare_sync_nonce'] : '';
        $at = isset($_SESSION['applecare_sync_nonce_at']) ? (int) $_SESSION['applecare_sync_nonce_at'] : 0;
        unset($_SESSION['applecare_sync_nonce'], $_SESSION['applecare_sync_nonce_at']);

        if ($nonce === '' || $stored === '' || ! hash_equals($stored, $nonce)) {
            return false;
        }
        if ($at < 1 || (time() - $at) > 60) {
            return false;
        }
        return true;
    }

    /**
     * Run the sync and return stdout/stderr, or stream it.
     */
    public function sync()
    {
        if (! $this->authorized('global')) {
            return $this->jsonError('Not authorized - admin access required', 403);
        }
        if (! $this->consumeSyncNonce()) {
            return $this->jsonError('Invalid or expired sync token', 403);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $stream = isset($_GET['stream']) && $_GET['stream'] === '1';
        if ($stream) {
            return $this->syncStream();
        }

        $scriptPath = realpath($this->module_path . '/sync_applecare.php');
        if (! $scriptPath || ! file_exists($scriptPath)) {
            return $this->jsonError('sync_applecare.php not found', 500);
        }

        $mrRoot = defined('APP_ROOT') ? APP_ROOT : dirname(dirname(dirname(dirname(__FILE__))));
        if (! is_dir($mrRoot) || ! file_exists($mrRoot . '/vendor/autoload.php')) {
            return $this->jsonError('MunkiReport root not found: ' . $mrRoot, 500);
        }

        $phpBin = PHP_BINARY ? PHP_BINARY : 'php';
        $cmd = escapeshellcmd($phpBin) . ' ' . escapeshellarg($scriptPath) . ' sync ' . escapeshellarg($mrRoot);

        $descriptorSpec = array(
            1 => array('pipe', 'w'),
            2 => array('pipe', 'w'),
        );

        $process = @proc_open($cmd, $descriptorSpec, $pipes, $mrRoot);
        if (! is_resource($process)) {
            return $this->jsonError('Failed to start sync process', 500);
        }

        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        jsonView(array(
            'success' => $exitCode === 0,
            'exit_code' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
        ));
    }

    public function stop_sync()
    {
        require_post();
        if (! $this->authorized('global')) {
            $this->jsonError('Not authorized - admin access required', 403);
            return;
        }

        try {
            $this->helper()->setStopFlag(true);
            jsonView(array(
                'success' => true,
                'message' => 'Stop signal sent. The sync will stop after processing the current device.',
            ));
        } catch (\Exception $e) {
            error_log('AppleCare: Failed to stop sync: ' . $e->getMessage());
            $this->jsonError('Failed to stop sync', 500);
        }
    }

    public function get_progress()
    {
        if (! $this->authorized('global')) {
            $this->jsonError('Not authorized - admin access required', 403);
            return;
        }

        $progress = $this->helper()->loadSyncProgress();
        if ($progress && isset($progress['devices']) && isset($progress['processed']) && is_array($progress['devices']) && is_array($progress['processed'])) {
            $total = count($progress['devices']);
            $processed = count($progress['processed']);
            jsonView(array(
                'success' => true,
                'has_progress' => true,
                'total' => $total,
                'processed' => $processed,
                'remaining' => $total - $processed,
            ));
            return;
        }

        jsonView(array(
            'success' => true,
            'has_progress' => false,
            'remaining' => 0,
        ));
    }

    public function reset_progress()
    {
        require_post();
        if (! $this->authorized('global')) {
            $this->jsonError('Not authorized - admin access required', 403);
            return;
        }

        $this->helper()->clearSyncProgress();
        jsonView(array(
            'success' => true,
            'message' => 'Sync progress has been reset. The next sync will start from the beginning.',
        ));
    }

    private function syncStream()
    {
        set_time_limit(0);
        ini_set('max_execution_time', '0');

        @ini_set('zlib.output_compression', '0');
        @ini_set('implicit_flush', '1');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no');
        header('Content-Encoding: none');

        ob_implicit_flush(true);
        echo ':' . str_repeat(' ', 4096) . "\n\n";
        flush();

        $helper = $this->helper();
        try {
            $helper->clearStopFlag();
            $excludeExisting = isset($_GET['exclude_existing']) && $_GET['exclude_existing'] === '1';
            $existingProgress = null;
            $loaded = $helper->loadSyncProgress();
            if (is_array($loaded) && isset($loaded['last_updated'])) {
                $age = time() - (int) $loaded['last_updated'];
                $sameMode = isset($loaded['exclude_existing']) && (bool) $loaded['exclude_existing'] === (bool) $excludeExisting;
                $processedCount = (isset($loaded['processed']) && is_array($loaded['processed'])) ? count($loaded['processed']) : 0;
                $totalCount = (isset($loaded['devices']) && is_array($loaded['devices'])) ? count($loaded['devices']) : 0;
                if ($age < 7200 && $sameMode && ($totalCount - $processedCount) > 0) {
                    $existingProgress = $loaded;
                    $this->sendEvent('output', 'Resuming previous sync (interrupted ' . (int) round($age / 60) . ' minutes ago, ' . ($totalCount - $processedCount) . ' devices remaining)...');
                    $this->sendEvent('resume', array(
                        'total' => $totalCount,
                        'processed' => $processedCount,
                        'remaining' => $totalCount - $processedCount,
                    ));
                } else {
                    $helper->clearSyncProgress();
                }
            }

            $helper->syncAllDevices(function ($message, $isError = false) {
                if ($isError) {
                    $this->sendEvent('error', $message);
                } else {
                    $this->sendEvent('output', $message);
                }
            }, $excludeExisting, true, true, $existingProgress);

            $this->sendEvent('complete', array(
                'exit_code' => 0,
                'success' => true,
            ));
        } catch (\Exception $e) {
            $this->sendEvent('error', 'Sync failed: ' . $e->getMessage());
            $this->sendEvent('complete', array(
                'exit_code' => 1,
                'success' => false,
            ));
        }
    }

    /**
     * Send a Server-Sent Event
     */
    private function sendEvent($event, $data)
    {
        if (is_array($data)) {
            $data = json_encode($data);
        } else {
            // Escape newlines and carriage returns for SSE format
            // Since we're sending line-by-line, this is mainly for safety
            $data = str_replace(["\n", "\r"], ['\\n', ''], $data);
        }
        
        echo "event: $event\n";
        echo "data: $data\n\n";
        $this->flushStream();
    }

    private function flushStream()
    {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
    }

    private function jsonError($message, $status = 500)
    {
        jsonView([
            'success' => false,
            'message' => $message,
        ], $status);
        exit;
    }

    /**
     * Per-serial cooldown between tab "Sync Now" AxM pulls.
     *
     * @return int
     */
    private function applecare_sync_serial_cooldown_seconds()
    {
        return 60;
    }

    /**
     * @param string $serial
     * @return string
     */
    private function applecare_sync_serial_cooldown_property($serial)
    {
        return 'sync_serial_' . $serial;
    }

    /**
     * Atomically start a sync_serial cooldown window.
     *
     * @param string $serial
     * @return array{ok:bool,retry_after:int}
     */
    private function applecare_sync_serial_try_acquire($serial)
    {
        $property = $this->applecare_sync_serial_cooldown_property($serial);
        $cooldown = $this->applecare_sync_serial_cooldown_seconds();
        $now = time();
        $cutoff = $now - $cooldown;

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $row = munkireport\models\Cache::where('module', 'applecare')
                ->where('property', $property)
                ->orderBy('id', 'desc')
                ->first(['id', 'timestamp']);

            if (!$row) {
                try {
                    munkireport\models\Cache::create([
                        'module' => 'applecare',
                        'property' => $property,
                        'value' => '1',
                        'timestamp' => $now,
                    ]);
                    return ['ok' => true, 'retry_after' => 0];
                } catch (\Exception $e) {
                    continue;
                }
            }

            $ts = (int) $row->timestamp;
            if ($ts > $cutoff) {
                $wait = $cooldown - ($now - $ts);
                return ['ok' => false, 'retry_after' => $wait > 0 ? $wait : 1];
            }

            $updated = munkireport\models\Cache::where('module', 'applecare')
                ->where('id', $row->id)
                ->where('timestamp', '<=', $cutoff)
                ->update(['value' => '1', 'timestamp' => $now]);
            if ($updated > 0) {
                // Drop duplicate property rows if any linger.
                munkireport\models\Cache::where('module', 'applecare')
                    ->where('property', $property)
                    ->where('id', '!=', $row->id)
                    ->delete();
                return ['ok' => true, 'retry_after' => 0];
            }
        }

        return ['ok' => false, 'retry_after' => $cooldown];
    }

    /**
     * Drop sync_serial cooldown after a failed AxM call so the user can retry.
     *
     * @param string $serial
     * @return void
     */
    private function applecare_sync_serial_cooldown_clear($serial)
    {
        $property = $this->applecare_sync_serial_cooldown_property($serial);
        $row = munkireport\models\Cache::where('module', 'applecare')
            ->where('property', $property)
            ->orderBy('id', 'desc')
            ->first(['id']);
        if ($row) {
            munkireport\models\Cache::where('module', 'applecare')
                ->where('id', $row->id)
                ->update(['value' => '0', 'timestamp' => 0]);
        }
    }

    /**
     * Get data for widgets
     *
     * @return void
     * @author tuxudo
     **/
    public function get_binary_widget($column = '')
    {
        $column = preg_replace('/[^A-Za-z0-9_]/', '', $column);
        try {
            $this->helper()->refreshCoverageStatus();
        } catch (\Throwable $e) {
            error_log('AppleCare get_binary_widget coverage refresh: ' . $e->getMessage());
        }

        // Handle purchase_source_name specially - need to translate purchase_source_id to names
        if ($column === 'purchase_source_name') {
            try {
                try {
                    $results = Applecare_model::selectRaw('applecare.purchase_source_id AS purchase_source_id')
                        ->selectRaw('COUNT(DISTINCT applecare.serial_number) AS count')
                        ->where('applecare.is_primary', 1)
                        ->whereNotNull('applecare.purchase_source_id')
                        ->where('applecare.purchase_source_id', '!=', '')
                        ->filter()
                        ->groupBy('applecare.purchase_source_id')
                        ->get();
                } catch (\Exception $e) {
                    error_log('AppleCare get_binary_widget error for purchase_source_name (query failed): ' . $e->getMessage());
                    error_log('AppleCare get_binary_widget error trace: ' . $e->getTraceAsString());
                    jsonView([]);
                    return;
                }

                $out = [];
                foreach ($results as $obj) {
                    if (empty($obj->purchase_source_id)) {
                        continue;
                    }
                    $resellerId = (string) $obj->purchase_source_id;
                    $resellerName = $this->helper()->getResellerName($resellerId);
                    $displayName = ($resellerName && $resellerName !== $resellerId)
                        ? $resellerName
                        : $resellerId;
                    $out[] = [
                        'label' => $displayName,
                        'count' => (int) $obj->count
                    ];
                }
                
                // Sort by count descending
                usort($out, function($a, $b) {
                    return $b['count'] - $a['count'];
                });

                jsonView($out);
                return;
            } catch (\Exception $e) {
                error_log('AppleCare get_binary_widget error for purchase_source_name: ' . $e->getMessage());
                error_log('AppleCare get_binary_widget error trace: ' . $e->getTraceAsString());
                jsonView(['error' => 'Failed to retrieve reseller data']);
                return;
            }
        }

        // Handle device_assignment_status specially - need to check released_from_org_date too
        if ($column === 'device_assignment_status') {
            try {
                // is_primary=1 is one row per device; aggregate status counts in SQL.
                // Empty / NULL / DEVICE_ASSIGNMENT_UNKNOWN + released date => RELEASED.
                // Derive status in a subquery, then GROUP BY that column — portable under
                // MariaDB/MySQL ONLY_FULL_GROUP_BY and SQLite (no GROUP BY of CASE expr).
                $statusExpr = "UPPER(CASE
                    WHEN applecare.released_from_org_date IS NOT NULL
                         AND (applecare.device_assignment_status IS NULL
                              OR applecare.device_assignment_status = ''
                              OR UPPER(applecare.device_assignment_status) = 'DEVICE_ASSIGNMENT_UNKNOWN')
                    THEN 'RELEASED'
                    WHEN applecare.device_assignment_status IS NOT NULL
                         AND applecare.device_assignment_status != ''
                    THEN applecare.device_assignment_status
                    ELSE 'UNKNOWN'
                END)";

                $inner = Applecare_model::selectRaw($statusExpr . ' AS status')
                    ->selectRaw('applecare.serial_number AS serial_number')
                    ->where('applecare.is_primary', 1)
                    ->filter();

                $results = Applecare_model::getConnectionResolver()
                    ->connection()
                    ->query()
                    ->fromSub($inner, 'applecare_assignment')
                    ->select('status')
                    ->selectRaw('COUNT(DISTINCT serial_number) AS count')
                    ->groupBy('status')
                    ->get();

                $status_labels = [
                    'ASSIGNED' => 'Assigned',
                    'UNASSIGNED' => 'Unassigned',
                    'RELEASED' => 'Released',
                    'DEVICE_ASSIGNMENT_UNKNOWN' => 'Unknown',
                    'UNKNOWN' => 'Unknown',
                ];

                // Merge statuses that share a display label (UNKNOWN + DEVICE_ASSIGNMENT_UNKNOWN).
                $counts_by_label = [];
                foreach ($results as $obj) {
                    $status = strtoupper(trim((string) $obj->status));
                    if ($status === '') {
                        continue;
                    }
                    $label = isset($status_labels[$status])
                        ? $status_labels[$status]
                        : ucfirst(strtolower($status));
                    if (! isset($counts_by_label[$label])) {
                        $counts_by_label[$label] = 0;
                    }
                    $counts_by_label[$label] += (int) $obj->count;
                }

                $out = [];
                foreach ($counts_by_label as $label => $count) {
                    $out[] = [
                        'label' => $label,
                        'count' => $count,
                    ];
                }

                usort($out, function ($a, $b) {
                    return $b['count'] - $a['count'];
                });

                jsonView($out);
                return;
            } catch (\Exception $e) {
                error_log('AppleCare get_binary_widget error for device_assignment_status: ' . $e->getMessage());
                jsonView(['error' => 'Failed to retrieve device assignment data']);
                return;
            }
        }

        // Handle enrolled_in_dep from mdm_status table
        if ($column === 'enrolled_in_dep') {
            try {
                // Count distinct devices by enrolled_in_dep status
                // Join with applecare to respect machine group filter and only show devices with AppleCare data
                // Use Eloquent query builder starting from mdm_status table
                $query = Applecare_model::getConnectionResolver()
                    ->connection()
                    ->table('mdm_status')
                    ->select('mdm_status.enrolled_in_dep AS label')
                    ->selectRaw('COUNT(DISTINCT mdm_status.serial_number) AS count')
                    ->leftJoin('reportdata', 'mdm_status.serial_number', '=', 'reportdata.serial_number')
                    ->leftJoin('applecare', 'mdm_status.serial_number', '=', 'applecare.serial_number')
                    ->where('applecare.is_primary', 1)
                    ->whereNotNull('mdm_status.enrolled_in_dep')
                    ->whereNotNull('applecare.device_assignment_status');
                
                // Apply machine group filter
                $filter = get_machine_group_filter();
                if (!empty($filter)) {
                    // Extract the WHERE clause content (remove leading WHERE/AND)
                    $filter_condition = preg_replace('/^\s*(WHERE|AND)\s+/i', '', $filter);
                    if (!empty($filter_condition)) {
                        $query->whereRaw($filter_condition);
                    }
                }
                
                $results = $query->groupBy('mdm_status.enrolled_in_dep')
                    ->orderBy('count', 'desc')
                    ->get()
                    ->map(function($item) {
                        return [
                            'label' => (string)$item->label,
                            'count' => (int)$item->count
                        ];
                    })
                    ->toArray();
                
                jsonView($results);
                return;
            } catch (\Exception $e) {
                error_log('AppleCare get_binary_widget error for enrolled_in_dep: ' . $e->getMessage());
                error_log('AppleCare get_binary_widget error trace: ' . $e->getTraceAsString());
                jsonView(['error' => 'Failed to retrieve enrolled_in_dep data']);
                return;
            }
        }

        $allowed_simple_columns = [
            'description',
            'paymentType',
            'isCanceled',
            'isRenewable',
            'status',
        ];
        if (! in_array($column, $allowed_simple_columns, true)) {
            jsonView([]);
            return;
        }

        $qc = 'applecare.' . $column;
        jsonView(
            Applecare_model::selectRaw($qc . ' AS label')
                ->selectRaw('COUNT(DISTINCT applecare.serial_number) AS count')
                ->where('applecare.is_primary', 1)
                ->whereNotNull($qc)
                ->filter()
                ->groupBy($qc)
                ->orderBy('count', 'desc')
                ->get()
                ->toArray()
        );
    }

    /**
     * Sync AppleCare data for a single serial number (public API endpoint)
     * 
     * @param string $serial_number Serial number to sync
     */
    public function sync_serial($serial_number = '')
    {
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            return $this->jsonError('POST required', 405);
        }

        if (empty($serial_number) || !$this->helper()->isValidSerial($serial_number)) {
            return $this->jsonError('Invalid serial number', 400);
        }

        $serial_number = strtoupper(trim((string) $serial_number));

        if (!authorized_for_serial($serial_number)) {
            return $this->jsonError('Not authorized for this device', 403);
        }

        $acquire = $this->applecare_sync_serial_try_acquire($serial_number);
        if (empty($acquire['ok'])) {
            $cooldown_remaining = (int) ($acquire['retry_after'] ?? $this->applecare_sync_serial_cooldown_seconds());
            jsonView([
                'success' => false,
                'message' => "Wait {$cooldown_remaining}s before another AppleCare sync for this Mac.",
                'retry_after' => $cooldown_remaining,
                'cooldown_seconds' => $this->applecare_sync_serial_cooldown_seconds(),
            ], 429);
            return;
        }

        try {
            $result = $this->helper()->syncSerial($serial_number);
        } catch (\Exception $e) {
            $result = ['success' => false, 'records' => 0, 'message' => 'Sync failed: ' . $e->getMessage()];
        }
        
        if ($result['success']) {
            jsonView([
                'success' => true,
                'message' => "Synced {$result['records']} coverage record(s)",
                'records' => $result['records'],
                'retry_after' => $this->applecare_sync_serial_cooldown_seconds(),
                'cooldown_seconds' => $this->applecare_sync_serial_cooldown_seconds(),
            ]);
        } else {
            // Release so a transient AxM error can be retried immediately.
            $this->applecare_sync_serial_cooldown_clear($serial_number);
            jsonView([
                'success' => false,
                'message' => $result['message'],
            ]);
        }
    }

    /**
     * Get AppleCare statistics for dashboard widget
     * Counts DEVICES by their coverage_status (computed when is_primary is set)
     */
    public function get_stats()
    {
        $data = [
            'total_devices' => 0,
            'active' => 0,
            'inactive' => 0,
            'expiring_soon' => 0,
        ];

        try {
            $this->helper()->refreshCoverageStatus();
            $counts = Applecare_model::filter()
                ->whereNotNull('device_assignment_status')
                ->where('is_primary', 1)
                ->selectRaw('coverage_status, COUNT(*) as count')
                ->groupBy('coverage_status')
                ->pluck('count', 'coverage_status');
            
            $data['active'] = $counts->get('active', 0);
            $data['expiring_soon'] = $counts->get('expiring_soon', 0);
            $data['inactive'] = $counts->get('inactive', 0);
            $data['total_devices'] = $data['active'] + $data['expiring_soon'] + $data['inactive'];

        } catch (\Throwable $e) {
            error_log('AppleCare get_stats error: ' . $e->getMessage());
        }

        jsonView($data);
    }

    /**
     * Get applecare information for serial_number
     * Returns the primary plan (is_primary=1), or falls back to latest end date if not set
     *
     * @param string $serial serial number
     **/
    public function get_data($serial_number = '')
    {
        // First try to get the primary plan (is_primary=1)
        $record = Applecare_model::select('applecare.*')
            ->whereSerialNumber($serial_number)
            ->filter()
            ->where('is_primary', 1)
            ->first();
        
        // Fallback to latest end date if no primary plan found (for records before migration)
        if (!$record) {
            $record = Applecare_model::select('applecare.*')
                ->whereSerialNumber($serial_number)
                ->filter()
                ->orderByRaw("COALESCE(endDateTime, '1970-01-01') DESC")
                ->first();
        }
        
        if ($record) {
            $data = $record->toArray();
            
            // Get the most recent last_fetched from all records for this serial
            $mostRecentFetched = Applecare_model::whereSerialNumber($serial_number)
                ->filter()
                ->max('last_fetched');
            
            // Use the most recent last_fetched if available
            if ($mostRecentFetched) {
                $data['last_fetched'] = $mostRecentFetched;
            }
            
            // Translate reseller ID to name if config exists
            if (!empty($data['purchase_source_id'])) {
                $resellerName = $this->helper()->getResellerName($data['purchase_source_id']);
                // Only set purchase_source_name if we found a translation (not just the ID)
                if ($resellerName && $resellerName !== $data['purchase_source_id']) {
                    $data['purchase_source_name'] = $resellerName;
                    $data['purchase_source_id_display'] = $data['purchase_source_id'];
                }
            }
            
            // Get enrolled_in_dep from mdm_status table
            $enrolled_in_dep = Applecare_model::getConnectionResolver()
                ->connection()
                ->table('mdm_status')
                ->where('serial_number', $serial_number)
                ->value('enrolled_in_dep');
            if ($enrolled_in_dep !== null) {
                $data['enrolled_in_dep'] = $enrolled_in_dep;
            }
            
            jsonView($data);
        } else {
            jsonView([]);
        }
    }

    /**
     * Recalculate is_primary and coverage_status for all devices
     * URL: /module/applecare/recalculate_primary
     * 
     * @return void JSON response with count of updated devices
     */
    public function recalculate_primary()
    {
        require_post();
        if (! $this->authorized('global')) {
            return $this->jsonError('Not authorized - admin access required', 403);
        }

        try {
            $helper = $this->helper();
            $helper->normalizeStoredReleasedStatus();

            $serials = Applecare_model::distinct()
                ->whereNotNull('serial_number')
                ->pluck('serial_number');

            $updated = 0;
            foreach ($serials as $serial) {
                if (empty($serial)) {
                    continue;
                }
                $helper->updatePrimaryPlan($serial);
                $updated++;
            }
            
            jsonView([
                'success' => true,
                'message' => "Recalculated is_primary and coverage_status for {$updated} devices"
            ]);
        } catch (\Exception $e) {
            error_log('AppleCare recalculate_primary failed: ' . $e->getMessage());
            jsonView([
                'success' => false,
                'error' => 'Recalculation failed',
            ]);
        }
    }

    /**
     * Admin-only: AxM assertions that are expired or within 30 days of exp.
     * Returns names and dates only — never the JWT.
     *
     * @return void
     */
    public function assertions_expiring()
    {
        if (! $this->authorized('global')) {
            return $this->jsonError('Not authorized - admin access required', 403);
        }

        $rows = $this->clientAssertionExpirySummaries($_ENV ?? []);
        $attention = [];
        foreach ($rows as $row) {
            if (! in_array($row['status'], ['soon', 'expired'], true)) {
                continue;
            }
            $attention[] = $row;
        }

        $names = [];
        $minDays = null;
        $soonCount = 0;
        $expiredCount = 0;
        foreach ($attention as $row) {
            $names[] = $row['name'];
            if ($row['status'] === 'expired') {
                $expiredCount++;
            } elseif ($row['status'] === 'soon') {
                $soonCount++;
            }
            if ($row['days_remaining'] !== null) {
                if ($minDays === null || $row['days_remaining'] < $minDays) {
                    $minDays = (int) $row['days_remaining'];
                }
            }
        }

        jsonView([
            'count' => count($attention),
            'soon_count' => $soonCount,
            'expired_count' => $expiredCount,
            'names' => $names,
            'min_days_remaining' => $minDays,
            'has_expired' => $expiredCount > 0,
            'assertions' => $attention,
        ]);
    }

    /**
     * Get admin status data for configuration display
     * Similar to jamf_admin.php's get_admin_data
     *
     * @return void
     **/
    public function get_admin_data()
    {
        if (! $this->authorized('global')) {
            return $this->jsonError('Not authorized - admin access required', 403);
        }

        // Get actual PHP max_execution_time (0 means unlimited)
        $max_execution_time = (int)ini_get('max_execution_time');

        // Admin JSON: never return raw API host or JWTs (mask URL; Yes/No for assertion).
        $default_api_url = getenv('APPLECARE_API_URL') ?: '';
        $data = [
            'api_url_configured' => false,
            'client_assertion_configured' => false,
            'rate_limit' => 25,
            'default_api_url' => $this->maskApiUrlHost($default_api_url),
            'default_client_assertion' => getenv('APPLECARE_CLIENT_ASSERTION') ? 'Yes' : 'No',
            'default_rate_limit' => '25',
            'max_execution_time' => $max_execution_time,
        ];

        // Check if default config is set
        $default_client_assertion = getenv('APPLECARE_CLIENT_ASSERTION');

        if ($default_api_url !== '') {
            $data['api_url_configured'] = true;
        }
        if (!empty($default_client_assertion)) {
            $data['client_assertion_configured'] = true;
        }

        // Org env keys: $_ENV only (avoid $_SERVER / request-header noise).
        $env_only = $_ENV ?? [];
        $org_env_re = '/^([A-Z0-9]+(?:_[A-Z0-9]+)*)_APPLECARE_(API_URL|CLIENT_ASSERTION|RATE_LIMIT)$/';
        foreach ($env_only as $key => $value) {
            if (! is_string($key) || ! is_string($value) || $value === '') {
                continue;
            }
            if (! preg_match($org_env_re, $key, $m)) {
                continue;
            }
            if ($m[2] === 'API_URL') {
                $data['api_url_configured'] = true;
            } elseif ($m[2] === 'CLIENT_ASSERTION') {
                $data['client_assertion_configured'] = true;
            }
        }

        // Get rate limit (check default first, then look for any org-specific).
        // 25 per minute is the maximum and the default. A lower setting is kept.
        $this->helper();
        $rate_limit = getenv('APPLECARE_RATE_LIMIT');
        if (!empty($rate_limit)) {
            $data['rate_limit'] = \munkireport\module\applecare\Applecare_helper::capRequestsPerMinute($rate_limit);
        } else {
            foreach ($env_only as $key => $value) {
                if (! is_string($key) || ! is_string($value) || $value === '') {
                    continue;
                }
                if (preg_match('/^[A-Z0-9]+(?:_[A-Z0-9]+)*_APPLECARE_RATE_LIMIT$/', $key)) {
                    $data['rate_limit'] = \munkireport\module\applecare\Applecare_helper::capRequestsPerMinute($value);
                    break;
                }
            }
        }
        $data['default_rate_limit'] = (string)$data['rate_limit'];

        // Org/default assertion names + JWT exp only (never the token).
        $data['client_assertions'] = $this->clientAssertionExpirySummaries($env_only);

        // Check reseller config file status
        $config_path = $this->normalizePath(APP_ROOT . '/local/module_configs/applecare_resellers.yml');
        $data['reseller_config'] = [
            'exists' => file_exists($config_path),
            'readable' => is_readable($config_path),
            'path' => $config_path,
            'valid' => false,
            'entry_count' => 0,
            'error' => null
        ];

        if ($data['reseller_config']['exists'] && $data['reseller_config']['readable']) {
            try {
                $config = Yaml::parseFile($config_path);
                if (is_array($config)) {
                    $data['reseller_config']['valid'] = true;
                    $data['reseller_config']['entry_count'] = count($config);
                } else {
                    $data['reseller_config']['error'] = 'Config file is not a valid YAML mapping';
                }
            } catch (\Exception $e) {
                $data['reseller_config']['error'] = $e->getMessage();
            }
        } elseif (!$data['reseller_config']['exists']) {
            $data['reseller_config']['error'] = 'Config file not found';
        } elseif (!$data['reseller_config']['readable']) {
            $data['reseller_config']['error'] = 'Config file is not readable (check permissions)';
        }

        jsonView($data);
    }

    /**
     * Summarize configured AxM client assertions for the admin UI.
     * Returns name + iat/exp dates only — never the JWT string.
     *
     * @param array $env_only Prefer $_ENV only (not $_SERVER).
     * @return array
     */
    private function clientAssertionExpirySummaries(array $env_only)
    {
        $candidates = [];
        $default = getenv('APPLECARE_CLIENT_ASSERTION');
        if (is_string($default) && $default !== '') {
            $candidates['default'] = $default;
        }

        foreach ($env_only as $key => $value) {
            if (! is_string($key) || ! is_string($value) || $value === '') {
                continue;
            }
            if ($key === 'APPLECARE_CLIENT_ASSERTION') {
                $candidates['default'] = $value;
                continue;
            }
            // Allow multi-segment prefixes (e.g. FOO_BAR_APPLECARE_CLIENT_ASSERTION).
            if (preg_match('/^([A-Z0-9]+(?:_[A-Z0-9]+)*)_APPLECARE_CLIENT_ASSERTION$/', $key, $m)) {
                $candidates[$m[1]] = $value;
            }
        }

        $rows = [];
        foreach ($candidates as $name => $jwt) {
            $rows[] = $this->decodeAssertionExpiryMeta((string) $name, (string) $jwt);
        }

        usort($rows, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });

        return $rows;
    }

    /**
     * Mask host in API URL for admin JSON (same idea as the admin UI).
     *
     * @param string $url
     * @return string
     */
    private function maskApiUrlHost($url)
    {
        $url = trim((string) $url);
        if ($url === '') {
            return '';
        }
        return preg_replace('#^(https?://)([^/]+)(/.*)?$#i', '$1***$3', $url) ?: '***';
    }

    /**
     * Decode JWT payload claims for display. Does not verify the signature
     * (expiry is an unencrypted claim); does not return the token.
     *
     * @param string $name
     * @param string $jwt
     * @return array
     */
    private function decodeAssertionExpiryMeta($name, $jwt)
    {
        $out = [
            'name' => $name,
            'iat' => null,
            'exp' => null,
            'days_remaining' => null,
            'status' => 'invalid',
        ];

        $jwt = trim(preg_replace('/\s+/', '', (string) $jwt), "\"'");
        $parts = explode('.', $jwt);
        if (count($parts) < 2) {
            return $out;
        }

        $payload = strtr($parts[1], '-_', '+/');
        $pad = strlen($payload) % 4;
        if ($pad > 0) {
            $payload .= str_repeat('=', 4 - $pad);
        }
        $json = base64_decode($payload, true);
        if ($json === false) {
            return $out;
        }
        $claims = json_decode($json, true);
        if (! is_array($claims) || ! isset($claims['exp']) || ! is_numeric($claims['exp'])) {
            return $out;
        }

        $exp = (int) $claims['exp'];
        if ($exp <= 0) {
            return $out;
        }
        $iat = (isset($claims['iat']) && is_numeric($claims['iat'])) ? (int) $claims['iat'] : null;
        $days = (int) floor(($exp - time()) / 86400);
        $out['exp'] = gmdate('Y-m-d', $exp);
        $out['iat'] = ($iat !== null && $iat > 0) ? gmdate('Y-m-d', $iat) : null;
        $out['days_remaining'] = $days;
        if ($days < 0) {
            $out['status'] = 'expired';
        } elseif ($days <= 30) {
            $out['status'] = 'soon';
        } else {
            $out['status'] = 'ok';
        }

        return $out;
    }

    /**
     * Get device count for sync operations
     * 
     * @return void
     */
    public function get_device_count()
    {
        if (! $this->authorized('global')) {
            return $this->jsonError('Not authorized - admin access required', 403);
        }

        $excludeExisting = isset($_GET['exclude_existing']) && $_GET['exclude_existing'] === '1';

        try {
            jsonView([
                'count' => $this->helper()->countDevices($excludeExisting, true),
                'exclude_existing' => $excludeExisting
            ]);
        } catch (\Exception $e) {
            jsonView([
                'count' => 0,
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * Get data for scroll widget
     *
     * @param string $column Column name (e.g., 'mdm_server')
     * @return void
     * @author tuxudo
     **/
    public function get_scroll_widget($column)
    {
        // Sanitize input - remove non-column name characters
        $column = preg_replace("/[^A-Za-z0-9_\-]/", '', $column);
        
        // Whitelist allowed columns to prevent column injection
        $allowed_columns = ['mdm_server'];
        
        if (empty($column) || !in_array($column, $allowed_columns)) {
            jsonView([]);
            return;
        }

        try {
            // Use Eloquent query builder with filter() for machine group filtering
            // Only count devices with primary plans (is_primary = 1)
            // Use COUNT(DISTINCT) because a device can have multiple coverage records
            // Column is whitelisted and sanitized above, safe to use in selectRaw
            $results = Applecare_model::selectRaw('applecare.' . $column . ' AS label')
                ->selectRaw('COUNT(DISTINCT applecare.serial_number) AS count')
                ->where('applecare.is_primary', 1)
                ->whereNotNull('applecare.' . $column)
                ->where('applecare.' . $column, '!=', '')
                ->filter()
                ->groupBy('applecare.' . $column)
                ->orderBy('count', 'desc')
                ->get()
                ->map(function($item) {
                    return [
                        'label' => (string)$item->label,
                        'count' => (int)$item->count
                    ];
                })
                ->toArray();
            
            jsonView($results);
        } catch (\Exception $e) {
            error_log("AppleCare: Error in get_scroll_widget for {$column}: " . $e->getMessage());
            error_log("AppleCare: Error trace: " . $e->getTraceAsString());
            jsonView([]);
        }
    }
} 
