<?php
/**
 * MikroTik RouterOS v7 Live Management Dashboard - Fully Configurable
 * Optimized for L009UIGS-2HaxD-IN running RouterOS v7.x (7.23) with SSL Support.
 * * Includes: 
 * - Session-Based Live Router configuration (No hardcoding required)
 * - Hotspot Users management
 * - Real-time Network Traffic Monitoring (HTML5 Canvas)
 * - Hybrid Response Parser (Resolves 0% CPU/RAM/Uptime bug on ROS v7 REST API)
 * - Dual Mode Transporter (cURL with stream context fallback if php_curl is disabled)
 * @author Ken Dedes (GC Network Labs) - https://gcnetwork.my.id
 * @version 1.2.2
 */

// Force disable error displaying to prevent PHP notices/warnings from polluting JSON responses
error_reporting(0);
ini_set('display_errors', 0);

// Start session to preserve connection credentials on-the-fly
session_start();

// --- DEFAULT CONFIGURATION (GC Network Labs Topology) ---
if (!isset($_SESSION['mkt_ip']))       $_SESSION['mkt_ip'] = '192.168.100.1';
if (!isset($_SESSION['mkt_user']))     $_SESSION['mkt_user'] = 'admin';
if (!isset($_SESSION['mkt_pass']))     $_SESSION['mkt_pass'] = 'kendedes';
if (!isset($_SESSION['mkt_protocol'])) $_SESSION['mkt_protocol'] = 'http';
if (!isset($_SESSION['mkt_port']))     $_SESSION['mkt_port'] = '80';

// Handle dynamic config updates from the Settings Widget
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_config') {
    $_SESSION['mkt_ip'] = trim($_POST['conn_ip'] ?? '192.168.100.1');
    $_SESSION['mkt_user'] = trim($_POST['conn_user'] ?? 'admin');
    $_SESSION['mkt_pass'] = trim($_POST['conn_pass'] ?? '');
    $_SESSION['mkt_protocol'] = $_POST['conn_proto'] === 'https' ? 'https' : 'http';
    $_SESSION['mkt_port'] = intval($_POST['conn_port'] ?? 443);
    
    header('Location: ' . $_SERVER['PHP_SELF'] . '?setup_success=1');
    exit;
}

/**
 * Sends a request to the MikroTik RouterOS v7 REST API.
 * Uses cURL if available, otherwise falls back gracefully to PHP streams (file_get_contents).
 * * @param string $endpoint The API path (e.g., 'ip/hotspot/user')
 * @param string $method GET, POST, PATCH, or DELETE
 * @param array|null $payload Data payload for POST/PATCH requests
 * @return array Response containing 'success', 'data', or 'error' message with details
 */
function query_mikrotik_api(string $endpoint, string $method = 'GET', ?array $payload = null): array {
    $url = $_SESSION['mkt_protocol'] . "://" . $_SESSION['mkt_ip'] . ":" . $_SESSION['mkt_port'] . "/rest/" . ltrim($endpoint, '/');
    $user = $_SESSION['mkt_user'];
    $pass = $_SESSION['mkt_pass'];

    // METHOD 1: cURL (If extension is enabled)
    if (function_exists('curl_init')) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_USERPWD, "$user:$pass");
        curl_setopt($ch, CURLOPT_TIMEOUT, 5); 
        
        // Disable SSL verification for local self-signed or wildcard environments
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0); 
        curl_setopt($ch, CURLOPT_USERAGENT, 'MikroTik REST PHP Client/1.2');
        curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);

        $headers = ['Accept: application/json'];
        if ($payload !== null) {
            $jsonData = json_encode($payload);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonData);
            $headers[] = 'Content-Type: application/json';
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        
        // Safety check to avoid deprecation warnings in PHP 8.0+
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }

        if ($response === false) {
            return [
                'success' => false,
                'error' => "cURL Error: " . $curlError . " [Target: " . $_SESSION['mkt_protocol'] . "://" . $_SESSION['mkt_ip'] . ":" . $_SESSION['mkt_port'] . "]"
            ];
        }

        $decoded = json_decode($response, true);
        if ($httpCode >= 200 && $httpCode < 300) {
            return ['success' => true, 'data' => $decoded ?? []];
        } else {
            $errorMessage = $decoded['detail'] ?? ($decoded['message'] ?? "HTTP Status Code: {$httpCode}");
            return ['success' => false, 'error' => "RouterOS Error: " . $errorMessage];
        }
    } 
    
    // METHOD 2: file_get_contents Streams (Fallback if cURL extension is missing)
    else {
        $auth = base64_encode("$user:$pass");
        $headers = [
            "Authorization: Basic $auth",
            "Accept: application/json",
            "User-Agent: MikroTik REST PHP Client/1.2-Fallback"
        ];
        
        $content = '';
        if ($payload !== null) {
            $headers[] = "Content-Type: application/json";
            $content = json_encode($payload);
        }

        $opts = [
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => $content,
                'timeout' => 5,
                'ignore_errors' => true // Allows reading response payload even on 4xx/5xx HTTP codes
            ],
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true
            ]
        ];

        $context = stream_context_create($opts);
        $response = @file_get_contents($url, false, $context);

        if ($response === false) {
            return [
                'success' => false,
                'error' => "Stream Fallback Error: Gagal membuka socket ke " . $_SESSION['mkt_ip'] . ". Pastikan IP/Domain benar."
            ];
        }

        // Extract HTTP code from stream response header
        $httpCode = 500;
        if (isset($http_response_header) && isset($http_response_header[0])) {
            preg_match('{HTTP\/\S*\s(\d\d\d)}', $http_response_header[0], $matches);
            if (isset($matches[1])) {
                $httpCode = intval($matches[1]);
            }
        }

        $decoded = json_decode($response, true);
        if ($httpCode >= 200 && $httpCode < 300) {
            return ['success' => true, 'data' => $decoded ?? []];
        } else {
            $errorMessage = $decoded['detail'] ?? ($decoded['message'] ?? "HTTP Status Code: {$httpCode}");
            return ['success' => false, 'error' => "RouterOS Stream Error: " . $errorMessage];
        }
    }
}

// --- API BACKEND ROUTER HANDLER ---
if (isset($_GET['api_action'])) {
    // Clear any previous output buffers to avoid PHP notices breaking JSON
    if (ob_get_level()) ob_end_clean();
    
    header('Content-Type: application/json');
    $action = $_GET['api_action'];

    switch ($action) {
        case 'get_stats':
            $res = query_mikrotik_api('system/resource');
            if ($res['success']) {
                $data = $res['data'];
                if (isset($data[0]) && is_array($data[0])) {
                    $data = $data[0];
                }
                
                $cpu = isset($data['cpu-load']) ? $data['cpu-load'] : 0;
                $freeMem = isset($data['free-memory']) ? intval($data['free-memory']) : 0;
                $totalMem = isset($data['total-memory']) ? intval($data['total-memory']) : 0;
                $uptime = $data['uptime'] ?? '0s';
                
                $cpuStr = $cpu . '%';
                $freeMemMiB = $freeMem > 0 ? round($freeMem / (1024 * 1024), 1) : 0;
                $totalMemMiB = $totalMem > 0 ? round($totalMem / (1024 * 1024), 1) : 0;
                $freeMemStr = $freeMemMiB . ' MiB';
                $totalMemStr = $totalMemMiB . ' MiB';
                $usedMem = max(0, $totalMem - $freeMem);
                $ramUsagePercent = $totalMem > 0 ? round(($usedMem / $totalMem) * 100, 1) : 0;
                $ramUsageStr = $ramUsagePercent . '%';
                
                echo json_encode([
                    'success' => true,
                    'cpu_load' => $cpuStr,
                    'free_memory' => $freeMemStr,
                    'total_memory' => $totalMemStr,
                    'ram_usage' => $ramUsageStr,
                    'uptime' => $uptime
                ]);
            } else {
                echo json_encode([
                    'success' => false,
                    'error' => "Gagal mengambil data resource: " . ($res['error'] ?? 'Unknown error')
                ]);
            }
            exit;

        case 'get_traffic':
            $res = query_mikrotik_api('interface');
            if ($res['success']) {
                $interfaces = $res['data'];
                if (isset($interfaces[0]) && is_array($interfaces[0])) {
                    $selectedInt = $interfaces[0];
                    foreach ($interfaces as $intf) {
                        if (isset($intf['name']) && ($intf['name'] === 'ether1' || strpos(strtolower($intf['name']), 'wan') !== false)) {
                            $selectedInt = $intf;
                            break;
                        }
                    }
                    
                    $txBytes = isset($selectedInt['tx-byte']) ? floatval($selectedInt['tx-byte']) : 0;
                    $rxBytes = isset($selectedInt['rx-byte']) ? floatval($selectedInt['rx-byte']) : 0;
                    $intName = $selectedInt['name'] ?? 'Unknown';
                    
                    echo json_encode([
                        'success' => true,
                        'tx_bytes' => $txBytes,
                        'rx_bytes' => $rxBytes,
                        'interface_name' => $intName
                    ]);
                } else {
                    echo json_encode([
                        'success' => false,
                        'error' => 'Data interface kosong'
                    ]);
                }
            } else {
                echo json_encode([
                    'success' => false,
                    'error' => "Gagal mengambil data interface: " . ($res['error'] ?? 'Unknown error')
                ]);
            }
            exit;

        case 'get_users':
            $allUsers = [];

            // Fetch Hotspot Users only
            $hotspot = query_mikrotik_api('ip/hotspot/user');
            if ($hotspot['success']) {
                $hData = (isset($hotspot['data'][0]) && is_array($hotspot['data'][0])) ? $hotspot['data'] : [$hotspot['data']];
                foreach ($hData as $u) {
                    if (empty($u) || !isset($u['name'])) continue;
                    $allUsers[] = [
                        'id' => $u['.id'] ?? $u['name'],
                        'name' => $u['name'],
                        'type' => 'hotspot',
                        'pass' => $u['password'] ?? '••••',
                        'profile' => $u['profile'] ?? 'default',
                        'limitUptime' => $u['limit-uptime'] ?? '',
                        'limitBytes' => isset($u['limit-bytes-total']) ? round($u['limit-bytes-total'] / (1024*1024)) . 'M' : '',
                        'status' => ($u['disabled'] ?? 'false') === 'true' ? 'Disabled' : 'Active'
                    ];
                }

                echo json_encode([
                    'success' => true,
                    'users' => $allUsers
                ]);
            } else {
                echo json_encode([
                    'success' => false,
                    'error' => "Gagal Terhubung ke Hotspot Router: " . ($hotspot['error'] ?? 'Unknown error')
                ]);
            }
            exit;

        case 'add_user':
            $name = trim($_POST['name'] ?? '');
            $pass = trim($_POST['password'] ?? '');
            $profile = $_POST['profile'] ?? '';
            $disabled = ($_POST['status'] ?? 'Active') === 'Disabled' ? 'yes' : 'no';
            if (empty($name)) {
                echo json_encode(['success' => false, 'error' => 'Username tidak boleh kosong.']);
                exit;
            }

            $payload = [
                'name' => $name,
                'password' => $pass,
                'disabled' => $disabled
            ];

            if (!empty($profile) && $profile !== 'default') {
                $payload['profile'] = $profile;
            }
            if (!empty($_POST['limit_uptime'])) {
                $payload['limit-uptime'] = $_POST['limit_uptime'];
            }
            if (!empty($_POST['limit_bytes'])) {
                $unit = strtoupper(substr($_POST['limit_bytes'], -1));
                $value = intval(substr($_POST['limit_bytes'], 0, -1));
                if ($unit === 'G') $payload['limit-bytes-total'] = $value * 1024 * 1024 * 1024;
                elseif ($unit === 'M') $payload['limit-bytes-total'] = $value * 1024 * 1024;
                else $payload['limit-bytes-total'] = intval($_POST['limit_bytes']);
            }

            $res = query_mikrotik_api('ip/hotspot/user/add', 'POST', $payload);
            echo json_encode($res);
            exit;

        case 'delete_user':
            $id = $_POST['id'] ?? '';

            if (empty($id)) {
                echo json_encode(['success' => false, 'error' => 'ID pengguna tidak valid.']);
                exit;
            }

            $endpoint = 'ip/hotspot/user';
            $deleteResult = query_mikrotik_api($endpoint . '/' . rawurlencode($id), 'DELETE');

            if (!$deleteResult['success']) {
                // Fallback to remove subcommand
                $fallbackPayload = ['.id' => $id];
                $fallbackResult = query_mikrotik_api($endpoint . '/remove', 'POST', $fallbackPayload);
                if ($fallbackResult['success']) {
                    echo json_encode($fallbackResult);
                    exit;
                }
            }

            echo json_encode($deleteResult);
            exit;

        case 'get_profiles':
            $type = $_GET['type'] ?? 'hotspot';
            if ($type !== 'hotspot') {
                echo json_encode(['success' => false, 'profiles' => [], 'error' => 'Only hotspot profiles supported']);
                exit;
            }

            $res = query_mikrotik_api('ip/hotspot/user/profile');
            if ($res['success']) {
                $profiles = [];
                $rawProfiles = (isset($res['data'][0]) && is_array($res['data'][0])) ? $res['data'] : [$res['data']];
                foreach ($rawProfiles as $p) {
                    if (empty($p)) continue;
                    $profiles[] = [
                        'name' => $p['name'] ?? '',
                        'rateLimit' => $p['rate-limit'] ?? 'Unlimited'
                    ];
                }
                echo json_encode(['success' => true, 'profiles' => $profiles]);
            } else {
                echo json_encode(['success' => false, 'profiles' => [], 'error' => $res['error'] ?? 'Gagal mengambil hotspot profiles']);
            }
            exit;

        case 'set_status':
            $id = $_POST['id'] ?? '';
            $status = $_POST['status'] ?? 'Active'; 
            $disabled = ($status === 'Disabled') ? 'yes' : 'no';
            $userName = $_POST['name'] ?? '';
            $userPass = $_POST['password'] ?? '';
            $userProfile = $_POST['profile'] ?? '';

            if (empty($id)) {
                echo json_encode(['success' => false, 'error' => 'ID tidak ditemukan.']);
                exit;
            }

            $endpoint = 'ip/hotspot/user';

            // First, delete the existing user
            $deleteRes = query_mikrotik_api($endpoint . '/' . rawurlencode($id), 'DELETE');
            
            // If delete fails, try fallback remove endpoint
            if (!$deleteRes['success']) {
                $fallbackPayload = ['.id' => $id];
                $deleteRes = query_mikrotik_api($endpoint . '/remove', 'POST', $fallbackPayload);
            }
            
            if ($deleteRes['success']) {
                // If delete succeeded, recreate with new disabled status
                $recreatePayload = [
                    'name' => $userName,
                    'disabled' => $disabled
                ];
                
                if (!empty($userPass)) {
                    $recreatePayload['password'] = $userPass;
                }
                if (!empty($userProfile) && $userProfile !== 'default') {
                    $recreatePayload['profile'] = $userProfile;
                }
                
                $recreateEndpoint = $endpoint . '/add';
                $res = query_mikrotik_api($recreateEndpoint, 'POST', $recreatePayload);
            } else {
                $res = $deleteRes;
            }
            
            echo json_encode($res);
            exit;
    }
}
?>
<?php
// Server-side hotspot profiles for initial dropdown rendering
$server_profiles = [];
$__res_profiles = query_mikrotik_api('ip/hotspot/user/profile');
if ($__res_profiles['success']) {
    $__raw = (isset($__res_profiles['data'][0]) && is_array($__res_profiles['data'][0])) ? $__res_profiles['data'] : [$__res_profiles['data']];
    foreach ($__raw as $__p) {
        if (empty($__p)) continue;
        $server_profiles[] = $__p['name'] ?? '';
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MikroTik Live Management Panel</title>
    <!-- Tailwind CSS -->
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            darkMode: 'class',
            theme: {
                extend: {
                    colors: {
                        mikrotik: {
                            50: '#f0f7ff',
                            100: '#e0effe',
                            500: '#0054a6', /* MikroTik Navy Blue */
                            600: '#00448a',
                            700: '#00356e',
                            accent: '#ff7f00' /* MikroTik Accent Orange */
                        }
                    }
                }
            }
        }
    </script>
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Fira+Code:wght@400;500&display=swap" rel="stylesheet">
    <style>
        body {
            font-family: 'Inter', sans-serif;
        }
        .code-font {
            font-family: 'Fira Code', monospace;
        }
        ::-webkit-scrollbar {
            width: 6px;
            height: 6px;
        }
        ::-webkit-scrollbar-track {
            background: rgba(0,0,0,0.05);
        }
        ::-webkit-scrollbar-thumb {
            background: rgba(0,0,0,0.2);
            border-radius: 4px;
        }
        ::-webkit-scrollbar-thumb:hover {
            background: rgba(0,0,0,0.3);
        }
        @keyframes spin-slow {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
        .animate-spin-slow {
            animation: spin-slow 12s linear infinite;
        }
    </style>
    <link rel="manifest" href="/manifest.json">
    <meta name="theme-color" content="#0054a6">
</head>
<body class="bg-gray-50 text-gray-800 transition-colors duration-200 min-h-screen flex flex-col">

<!-- PWA Install Button (hidden until prompt) -->
<button id="pwa-install-btn" style="position:fixed;right:16px;bottom:90px;display:none;z-index:60;padding:10px 14px;background:#0054a6;color:#fff;border-radius:10px;border:none;box-shadow:0 6px 18px rgba(0,0,0,0.12);font-weight:600;">Install App</button>

<!-- Main Navigation Header -->
<header class="bg-gradient-to-r from-mikrotik-700 to-mikrotik-500 text-white shadow-lg sticky top-0 z-40">
    <div class="max-w-5xl mx-auto px-4 py-3 sm:px-6 lg:px-8 flex flex-col sm:flex-row justify-between items-center gap-4">
        <!-- Logo and Router Spec -->
        <div class="flex items-center space-x-3">
            <div class="bg-white p-1.5 rounded-lg shadow-inner animate-pulse">
                <svg class="w-8 h-8 text-mikrotik-500" fill="currentColor" viewBox="0 0 24 24">
                    <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-1 17.93c-3.95-.49-7-3.85-7-7.93 0-.62.08-1.21.21-1.79L9 15v1c0 1.1.9 2 2 2v1.93zm6.9-2.53c-.26-.81-1-1.4-1.9-1.4h-1v-3c0-.55-.45-1-1-1h-6v-2h2c.55 0 1-.45 1-1V7h2c1.1 0 2-.9 2-2v-.41c2.93 1.19 5 4.06 5 7.41 0 2.08-.8 3.97-2.1 5.39z"/>
                </svg>
            </div>
            <div>
                <h1 class="text-xl font-bold tracking-tight">GC Network - MikroTik RouterOS <span class="text-xs bg-mikrotik-accent text-white font-semibold px-2 py-0.5 rounded-full ml-1">v7.23</span></h1>
                <p class="text-xs text-blue-100 flex items-center gap-2">
                    <span id="connection-indicator" class="inline-block w-2.5 h-2.5 rounded-full bg-amber-400 animate-pulse"></span>
                    <span id="connection-text">Menghubungkan ke RouterOS (<?php echo $_SESSION['mkt_ip']; ?>)...</span>
                </p>
            </div>
        </div>

        <!-- Connection Settings Popup Button -->
        <button onclick="toggleSettingsModal()" class="flex items-center gap-2 bg-white/10 hover:bg-white/20 text-white border border-white/20 px-3 py-1.5 rounded-lg text-xs font-semibold shadow-inner transition-all focus:outline-none cursor-pointer">
            <svg class="w-4 h-4 text-amber-300 animate-spin-slow" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/>
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
            </svg>
            <span>Koneksi API</span>
        </button>
    </div>
</header>

<!-- CONNECTION SETTINGS POPUP MODAL -->
<div id="settings-modal" class="fixed inset-0 z-50 hidden flex items-center justify-center bg-black/60 backdrop-blur-sm transition-all duration-300">
    <div class="bg-white rounded-2xl shadow-2xl border border-gray-100 max-w-md w-full mx-4 overflow-hidden transform scale-95 transition-transform duration-300" id="settings-modal-content">
        <!-- Modal Header -->
        <div class="bg-gradient-to-r from-mikrotik-700 to-mikrotik-500 text-white px-5 py-4 flex justify-between items-center">
            <h3 class="font-bold text-sm tracking-wide flex items-center gap-2">
                <span>⚡ Parameter REST API RouterOS</span>
            </h3>
            <button onclick="toggleSettingsModal()" class="text-white/80 hover:text-white transition-all focus:outline-none cursor-pointer">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                </svg>
            </button>
        </div>
        
        <!-- Modal Body & Form -->
        <form method="POST" class="p-5 space-y-4">
            <input type="hidden" name="action" value="update_config">
            
            <div class="space-y-3">
                <div class="grid grid-cols-3 gap-3">
                    <div class="col-span-1">
                        <label class="block text-[10px] font-semibold text-gray-500 uppercase mb-1">Protokol</label>
                        <select name="conn_proto" class="w-full text-xs bg-gray-50 border border-gray-300 rounded-lg px-2.5 py-2 text-gray-800 focus:outline-none focus:ring-2 focus:ring-mikrotik-500 font-semibold text-mikrotik-500">
                            <option value="https" <?php echo $_SESSION['mkt_protocol'] === 'https' ? 'selected' : ''; ?>>HTTPS</option>
                            <option value="http" <?php echo $_SESSION['mkt_protocol'] === 'http' ? 'selected' : ''; ?>>HTTP</option>
                        </select>
                    </div>
                    <div class="col-span-2">
                        <label class="block text-[10px] font-semibold text-gray-500 uppercase mb-1">IP / Domain Router</label>
                        <input type="text" name="conn_ip" value="<?php echo htmlspecialchars($_SESSION['mkt_ip']); ?>" required placeholder="192.168.100.1" class="w-full text-xs bg-gray-50 border border-gray-300 rounded-lg px-3 py-2 text-gray-800 focus:outline-none focus:ring-2 focus:ring-mikrotik-500 font-mono">
                    </div>
                </div>

                <div class="grid grid-cols-3 gap-3">
                    <div>
                        <label class="block text-[10px] font-semibold text-gray-500 uppercase mb-1">Port</label>
                        <input type="number" name="conn_port" value="<?php echo htmlspecialchars($_SESSION['mkt_port']); ?>" required class="w-full text-xs bg-gray-50 border border-gray-300 rounded-lg px-3 py-2 text-gray-800 focus:outline-none focus:ring-2 focus:ring-mikrotik-500 font-mono">
                    </div>
                    <div>
                        <label class="block text-[10px] font-semibold text-gray-500 uppercase mb-1">Username</label>
                        <input type="text" name="conn_user" value="<?php echo htmlspecialchars($_SESSION['mkt_user']); ?>" required class="w-full text-xs bg-gray-50 border border-gray-300 rounded-lg px-3 py-2 text-gray-800 focus:outline-none focus:ring-2 focus:ring-mikrotik-500 font-mono">
                    </div>
                    <div>
                        <label class="block text-[10px] font-semibold text-gray-500 uppercase mb-1">Password</label>
                        <input type="password" name="conn_pass" value="<?php echo htmlspecialchars($_SESSION['mkt_pass']); ?>" placeholder="Password" class="w-full text-xs bg-gray-50 border border-gray-300 rounded-lg px-3 py-2 text-gray-800 focus:outline-none focus:ring-2 focus:ring-mikrotik-500 font-mono">
                    </div>
                </div>
            </div>
            
            <div class="bg-gray-50 -mx-5 -mb-5 px-5 py-3.5 flex justify-end gap-2 border-t border-gray-100">
                <button type="button" onclick="toggleSettingsModal()" class="px-3.5 py-1.5 border border-gray-300 rounded-lg text-xs font-semibold text-gray-700 hover:bg-gray-100 transition-all cursor-pointer">
                    Batal
                </button>
                <button type="submit" class="bg-mikrotik-accent hover:bg-orange-600 text-white font-semibold text-xs px-4 py-1.5 rounded-lg transition-all shadow-md cursor-pointer">
                    Terapkan & Hubungkan
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Connection Warning Banner (Hidden if connected) -->
<div id="connection-warning" class="hidden bg-rose-50 border-b border-rose-100 p-4">
    <div class="max-w-5xl mx-auto flex items-center gap-3">
        <svg class="w-6 h-6 text-rose-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
        </svg>
        <div class="flex-grow">
            <p class="text-sm font-semibold text-rose-800">Koneksi REST API MikroTik Gagal!</p>
            <div class="text-xs text-rose-600 space-y-1">
                <p>1. Jika port <strong class="font-semibold">www-ssl (HTTPS)</strong> diaktifkan dengan sertifikat Let's Encrypt Anda (<code class="bg-rose-100 px-1 py-0.5 rounded">*.gcnetwork.my.id</code>), ganti IP di atas dengan domain router Anda (contoh: <strong class="font-mono text-slate-800">hexs.gcnetwork.my.id</strong>) agar verifikasi SSL/HTTPS sukses berjalan!</p>
                <p>2. Periksa menu <strong class="font-semibold">IP -> Services</strong> di WinBox dan pastikan service <strong class="font-mono">www-ssl</strong> (Port 443) atau <strong class="font-mono">www</strong> (Port 80) aktif.</p>
                <p class="pt-1 text-slate-700 font-mono text-[10px]" id="raw-error-details"></p>
            </div>
        </div>
    </div>
</div>

<!-- Notification Toast Box -->
<div id="toast-container" class="fixed top-20 right-4 z-50 space-y-2 pointer-events-none"></div>

<main class="flex-grow max-w-5xl w-full mx-auto px-4 py-6 sm:px-6 lg:px-8 grid grid-cols-1 lg:grid-cols-12 gap-6">
    
    <!-- LEFT COLUMN: Input Forms & Real-time Traffic Graph (Cols: 1 to 4) -->
    <section class="lg:col-span-5 space-y-6">
        
        <div class="bg-white rounded-xl shadow-md border border-gray-100 overflow-hidden">
            <div id="form-single" class="p-5 space-y-4">
                <h2 class="text-base font-bold text-gray-900 uppercase tracking-tight border-b pb-2 mb-4">Tambah Hotspot User</h2>
                <form id="add-user-form" onsubmit="handleSingleUserAdd(event)" class="space-y-4">
                    <div class="grid grid-cols-2 gap-3">
                        <input type="hidden" id="user-type" value="hotspot">
                        <div>
                            <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Status Awal</label>
                            <select id="user-status" class="w-full text-sm bg-gray-50 border border-gray-300 rounded-lg px-3 py-2 text-gray-800 focus:outline-none focus:ring-2 focus:ring-mikrotik-500">
                                <option value="Active">Aktif (Enabled)</option>
                                <option value="Disabled">Nonaktif (Disabled)</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Profil</label>
                            <select id="user-profile" class="w-full text-sm bg-gray-50 border border-gray-300 rounded-lg px-3 py-2 text-gray-800 focus:outline-none focus:ring-2 focus:ring-mikrotik-500">
                                <?php if (!empty($server_profiles)): ?>
                                    <option value="">(default router)</option>
                                    <?php foreach ($server_profiles as $__idx => $__prof): ?>
                                        <option value="<?php echo htmlspecialchars($__prof); ?>" <?php echo $__idx === 0 ? 'selected' : ''; ?>><?php echo htmlspecialchars($__prof); ?></option>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <option value="">(default router)</option>
                                <?php endif; ?>
                            </select>
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Username / ID Login</label>
                        <input type="text" id="user-name" required placeholder="Contoh: ken_dedes" class="w-full text-sm bg-gray-50 border border-gray-300 rounded-lg px-3 py-2 text-gray-800 focus:outline-none focus:ring-2 focus:ring-mikrotik-500">
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Password</label>
                        <input type="password" id="user-pass" placeholder="Password" class="w-full text-sm bg-gray-50 border border-gray-300 rounded-lg px-3 py-2 text-gray-800 focus:outline-none focus:ring-2 focus:ring-mikrotik-500">
                    </div>

                    <!-- Variable Section based on Service Selected -->
                    <div id="additional-fields" class="space-y-3"></div>

                    <div class="pt-2 flex gap-3">
                        <button type="submit" id="submit-btn" class="flex-1 bg-mikrotik-500 hover:bg-mikrotik-600 text-white font-semibold py-2 px-4 rounded-lg shadow-md transition-all flex items-center justify-center gap-2">
                            <svg class="w-4 h-4 animate-spin hidden" id="spinner" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                            </svg>
                            <span id="btn-text">Daftarkan</span>
                        </button>
                        <button type="button" onclick="clearForm()" class="bg-gray-100 hover:bg-gray-200 text-gray-700 py-2 px-3 rounded-lg text-sm transition-all" title="Reset fields">
                            Reset
                        </button>
                    </div>
                </form>
            </div>
        </div>


        <!-- System Traffic Real-Time Graph Canvas -->
        <div class="bg-white rounded-xl shadow-md border border-gray-100 p-4 space-y-3">
            <h3 class="text-xs font-semibold text-gray-500 uppercase tracking-wider flex items-center justify-between">
                <span>Internet Trafik monitor - L009UIGS-2HaxD-IN</span>
                <span class="text-[10px] text-emerald-500 font-mono" id="live-bitrate">TX: ... Mbps | RX: ... Mbps</span>
            </h3>
            <canvas id="traffic-canvas" class="w-full h-24 bg-gray-900 rounded-lg"></canvas>
            
            <!-- Quick System Stats Monitor -->
            <div class="grid grid-cols-3 gap-2 text-xs pt-1">
                <div class="bg-gray-50 border border-gray-100 px-3 py-2 rounded-lg flex flex-col">
                    <span class="text-[10px] font-semibold text-gray-400 uppercase">CPU Load</span>
                    <span class="font-bold text-gray-700 text-sm mt-0.5" id="cpu-load">...</span>
                </div>
                <div class="bg-gray-50 border border-gray-100 px-3 py-2 rounded-lg flex flex-col">
                    <span class="text-[10px] font-semibold text-gray-400 uppercase">Usage RAM</span>
                    <span class="font-bold text-gray-700 text-sm mt-0.5" id="ram-usage">...</span>
                </div>
                <div class="bg-gray-50 border border-gray-100 px-3 py-2 rounded-lg flex flex-col">
                    <span class="text-[10px] font-semibold text-gray-400 uppercase">Uptime</span>
                    <span class="font-bold text-gray-700 text-sm mt-0.5" id="router-uptime">...</span>
                </div>
            </div>
        </div>

    </section>

    <!-- RIGHT COLUMN: Live User Database Table & Router Filters (Cols: 5 to 12) -->
    <section class="lg:col-span-7 space-y-6">
        
        <div class="bg-white rounded-xl shadow-md border border-gray-100 overflow-hidden flex flex-col h-[490px]">
            
            <!-- Filter Actions Container -->
            <div class="p-5 border-b border-gray-100">
                <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-3">
<div>
                            <h2 class="text-lg font-bold text-gray-900 flex items-center gap-2">
                                <svg class="w-5 h-5 text-mikrotik-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"/>
                                </svg>
                                DAFTAR PENGGUNA
                            </h2>
                            <p class="text-xs text-gray-500 mt-1">User aktif = <span id="user-count-display">0</span> total user</p>
                        </div>
                    
                    <!-- Real-Time Search Dynamic Input -->
                    <div class="relative w-full sm:w-64">
                        <span class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-gray-400">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                            </svg>
                        </span>
                        <input type="text" id="search-bar" oninput="handleSearch(this.value)" placeholder="Cari nama, profil atau status..." class="w-full text-xs pl-9 pr-4 py-2 bg-gray-50 border border-gray-300 rounded-lg text-gray-800 focus:outline-none focus:ring-2 focus:ring-mikrotik-500">
                    </div>
                </div>
            </div>

            <!-- Scrollable Table Body -->
            <div class="flex-1 min-h-0 overflow-hidden relative">
                <!-- Loading Overlay -->
                <div id="table-loading-overlay" class="absolute inset-0 bg-white/75 flex items-center justify-center z-10">
                    <div class="flex flex-col items-center gap-2">
                        <svg class="w-10 h-10 animate-spin text-mikrotik-500" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                        </svg>
                        <span class="text-xs font-semibold text-gray-500">Membaca data RouterOS...</span>
                    </div>
                </div>

                <div class="h-full min-h-0 max-h-[405px] overflow-x-auto overflow-y-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-left">
                        <thead class="sticky top-0 bg-gray-50 text-[11px] font-bold text-gray-500 uppercase tracking-wider z-20">
                            <tr class="leading-tight">
                                <th class="px-3 py-2 text-center w-10">
                                    <input type="checkbox" id="select-all" onchange="toggleSelectAll(this.checked)" class="rounded text-mikrotik-500 focus:ring-mikrotik-500">
                                </th>
                                <th class="px-3 py-2">Nama</th>
                                <th class="px-3 py-2">Profil</th>
                                <th class="px-3 py-2">Limit</th>
                                <th class="px-3 py-2">Status</th>
                                <th class="px-3 py-2 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="user-table-body" class="divide-y divide-gray-100 text-xs text-gray-700">
                            <!-- Dynamic Router rows will be loaded dynamically -->
                        </tbody>
                    </table>
                    
                    <div id="no-users-view" class="hidden p-8 text-center text-gray-500">
                        <svg class="w-12 h-12 text-gray-300 mx-auto mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.172 16.172a4 4 0 015.656 0M9 10h.01M15 10h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                        </svg>
                        Tidak ada user ditemukan di dalam filter ini.
                    </div>
                </div>
            </div>

        </div>

        <!-- Multi-User Action Quick Tools (Moved & Optimized) -->
        <div class="bg-white rounded-xl shadow-md border border-gray-100 p-5 space-y-4">
            <h2 class="text-sm font-bold text-gray-900 uppercase tracking-wider text-gray-500 flex items-center justify-between">
                <span>Kontrol Tindakan Cepat</span>
                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-rose-100 text-rose-800" id="selected-count">0 Terpilih</span>
            </h2>
            
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
                <button onclick="bulkDelete()" class="px-4 py-2.5 bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 rounded-lg font-medium text-xs flex items-center justify-center gap-2 transition-all">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
                    </svg>
                    Hapus
                </button>
                
                <button onclick="bulkStatusChange('Active')" class="px-4 py-2.5 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 rounded-lg font-medium text-xs flex items-center justify-center gap-2 transition-all">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    Aktifkan
                </button>
                
                <button onclick="bulkStatusChange('Disabled')" class="px-4 py-2.5 bg-gray-50 hover:bg-gray-100 text-gray-700 border border-gray-200 rounded-lg font-medium text-xs flex items-center justify-center gap-2 transition-all">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636"/>
                    </svg>
                    Nonaktifkan
                </button>

                <button onclick="loadUsersFromRouter()" class="px-4 py-2.5 bg-sky-50 hover:bg-sky-100 text-sky-700 border border-sky-200 rounded-lg font-medium text-xs flex items-center justify-center gap-2 transition-all">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <polyline points="23 4 23 10 17 10" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"/>
                        <polyline points="1 20 1 14 7 14" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"/>
                        <path d="M3.51 9a9 9 0 0114.83-3.36L23 10" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"/>
                        <path d="M20.49 15a9 9 0 01-14.83 3.36L1 14" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"/>
                    </svg>
                    Refresh
                </button>
            </div>
        </div>

    </section>
</main>

<footer class="sticky bottom-0 bg-white border-t border-gray-100 py-2 px-4 text-xs text-gray-400 z-30 flex items-center justify-center">
    <p class="m-0">© 2026 GC Network Home Lab - L009UIGS-2HaxD-IN Live RouterOS API Dashboard Panel.</p>
</footer>

<!-- JavaScript Engine Code -->
<script>
    /**
     * Primary JS Core for MikroTik Live Router API Communication.
     */

    // Live In-Memory User Array
    let users = [];

    // Configuration / Pagination State Controls
    let currentDbTab = 'all'; 
    let searchQuery = '';
    let currentPage = 1;
    const itemsPerPage = 9999; // Display all users without pagination
    let selectedUserIds = new Set();
    
    // Live Traffic monitoring byte caches
    let lastTxBytes = 0;
    let lastRxBytes = 0;
    let lastCheckTime = Date.now();
    let trafficPoints = Array(30).fill(0);
    let canvas, ctx;

    function safeSetInnerText(id, value) {
        const el = document.getElementById(id);
        if (el) el.innerText = value;
    }

    function safeToggleHidden(id, hidden) {
        const el = document.getElementById(id);
        if (el) {
            if (hidden) el.classList.add('hidden');
            else el.classList.remove('hidden');
        }
    }

    /**
     * Trigger initialization when DOM is loaded
     */
    window.onload = function() {
        initTrafficChart();
        loadSystemResources();
        loadUsersFromRouter();
        
        // Initialize single user form with default type
        const userTypeElement = document.getElementById('user-type');
        const defaultUserType = userTypeElement ? userTypeElement.value || 'hotspot' : 'hotspot';
        adjustFormFields(defaultUserType);
        
        // Setup intervals for real-time tracking
        setInterval(loadSystemResources, 5000); // Check resources every 5s
        setInterval(loadLiveTrafficRates, 2000); // Update traffic every 2s
    }

    /**
     * Switch Database Table tabs filters
     */
    function switchDbTab(tab) {
        currentDbTab = tab;
        currentPage = 1;
        
        ['all', 'hotspot', 'ppp', 'system'].forEach(t => {
            const el = document.getElementById(`db-tab-${t}`);
            if (el) {
                if(t === tab) {
                    el.className = "px-4 py-2 font-semibold border-b-2 border-mikrotik-500 text-mikrotik-500 focus:outline-none";
                } else {
                    el.className = "px-4 py-2 font-medium text-gray-500 border-b-2 border-transparent hover:text-gray-700 focus:outline-none";
                }
            }
        });

        renderUserTable();
    }

    /**
     * Adjust UI fields dynamically based on service layer choice (Hotspot/PPPoE/System Admins)
     */
    function adjustFormFields(type) {
        const fieldContainer = document.getElementById('additional-fields');
        const profileSelect = document.getElementById('user-profile');
        
        fieldContainer.innerHTML = '';
        profileSelect.innerHTML = '<option value="">Loading profiles...</option>';
        profileSelect.disabled = true;
        // Only hotspot UI is supported: fetch hotspot profiles
        fetch('?api_action=get_profiles&type=hotspot')
            .then(res => res.json())
            .then(data => {
                profileSelect.innerHTML = '';
                if (data.success && data.profiles && data.profiles.length > 0) {
                    const defaultOpt = document.createElement('option');
                    defaultOpt.value = '';
                    defaultOpt.textContent = '(default router)';
                    profileSelect.appendChild(defaultOpt);
                    
                    data.profiles.forEach((profile, idx) => {
                        const opt = document.createElement('option');
                        opt.value = profile.name;
                        opt.textContent = `${profile.name}`;
                        if (idx === 0) opt.selected = true;
                        profileSelect.appendChild(opt);
                    });
                } else {
                    const opt = document.createElement('option');
                    opt.value = '';
                    opt.textContent = '(default router)';
                    profileSelect.appendChild(opt);
                }
                profileSelect.disabled = false;
            })
            .catch(() => {
                profileSelect.innerHTML = '<option value="">(default router)</option>';
                profileSelect.disabled = false;
            });
    }

    /**
     * Show premium Toast Notifications
     */
    function showToast(title, message, type = 'success') {
        const toastContainer = document.getElementById('toast-container');
        const id = 'toast-' + Math.random().toString(36).substr(2, 9);
        
        let colorClasses = 'bg-white border-l-4 border-emerald-500 text-gray-800';
        let iconSvg = `<svg class="w-5 h-5 text-emerald-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>`;

        if(type === 'error') {
            colorClasses = 'bg-white border-l-4 border-rose-500 text-gray-800';
            iconSvg = `<svg class="w-5 h-5 text-rose-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>`;
        } else if(type === 'info') {
            colorClasses = 'bg-white border-l-4 border-sky-500 text-gray-800';
            iconSvg = `<svg class="w-5 h-5 text-sky-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>`;
        }

        const toast = document.createElement('div');
        toast.id = id;
        toast.className = `p-4 rounded-lg shadow-lg flex items-start gap-3 border border-gray-200 transition-all duration-300 transform translate-x-12 opacity-0 max-w-sm pointer-events-auto ${colorClasses}`;
        toast.innerHTML = `
            <div class="flex-shrink-0">${iconSvg}</div>
            <div class="flex-grow">
                <p class="text-xs font-bold">${title}</p>
                <p class="text-[11px] text-gray-500 mt-0.5">${message}</p>
            </div>
            <button onclick="dismissToast('${id}')" class="text-gray-400 hover:text-gray-600 focus:outline-none">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
            </button>
        `;

        toastContainer.appendChild(toast);
        setTimeout(() => toast.classList.remove('translate-x-12', 'opacity-0'), 50);
        setTimeout(() => dismissToast(id), 5000);
    }

    function dismissToast(id) {
        const toast = document.getElementById(id);
        if(toast) {
            toast.classList.add('translate-x-12', 'opacity-0');
            setTimeout(() => toast.remove(), 300);
        }
    }

    /**
     * AJAX fetch of RouterOS CPU, RAM and uptime status
     */
    function loadSystemResources() {
        fetch('?api_action=get_stats')
            .then(async res => {
                const text = await res.text();
                try {
                    return JSON.parse(text);
                } catch(e) {
                    throw new Error(text);
                }
            })
            .then(data => {
                const indicator = document.getElementById('connection-indicator');
                const connText = document.getElementById('connection-text');
                const warningBanner = document.getElementById('connection-warning');

                if (data.success) {
                    safeSetInnerText('cpu-load', data.cpu_load);
                    safeSetInnerText('ram-usage', data.ram_usage);
                    safeSetInnerText('router-uptime', data.uptime);
                    
                    if (indicator) indicator.className = "inline-block w-2.5 h-2.5 rounded-full bg-emerald-400 animate-pulse";
                    safeSetInnerText('connection-text', "Online: RouterOS (<?php echo $_SESSION['mkt_ip']; ?>)");
                    safeToggleHidden('connection-warning', true);
                    safeSetInnerText('raw-error-details', '');
                } else {
                    if (indicator) indicator.className = "inline-block w-2.5 h-2.5 rounded-full bg-rose-500 animate-pulse";
                    safeSetInnerText('connection-text', "Koneksi Terputus");
                    safeToggleHidden('connection-warning', false);
                    safeSetInnerText('raw-error-details', data.error || "Gagal parsing output router.");
                }
            })
            .catch(err => {
                console.error("Resources fetch error: ", err);
                const indicator = document.getElementById('connection-indicator');
                if (indicator) indicator.className = "inline-block w-2.5 h-2.5 rounded-full bg-rose-500 animate-pulse";
                safeSetInnerText('connection-text', "Koneksi Terputus");
                safeToggleHidden('connection-warning', false);
                safeSetInnerText('raw-error-details', err.message);
            });
    }

    /**
     * Fetch all active database entries from RouterOS
     */
    function loadUsersFromRouter() {
        const overlay = document.getElementById('table-loading-overlay');
        overlay.classList.remove('hidden');

        fetch('?api_action=get_users')
            .then(async res => {
                const text = await res.text();
                try {
                    return JSON.parse(text);
                } catch(e) {
                    throw new Error(text);
                }
            })
            .then(data => {
                overlay.classList.add('hidden');
                if (data.success) {
                    users = data.users;
                    updateStatistics();
                    renderUserTable();
                } else {
                    showToast('Koneksi Gagal', data.error, 'error');
                }
            })
            .catch(err => {
                overlay.classList.add('hidden');
                console.error("Users load error: ", err);
                showToast('Koneksi Error', 'Gagal memanggil REST API router.', 'error');
                safeToggleHidden('connection-warning', false);
                safeSetInnerText('raw-error-details', "Detail Error: " + err.message);
            });
    }

    /**
     * Update header counters
     */
    function updateStatistics() {
        safeSetInnerText('selected-count', `${selectedUserIds.size} Terpilih`);
        
        const countAll = users.length;
        const countActive = users.filter(u => u.status && u.status.toLowerCase() === 'active').length;
        
        safeSetInnerText('user-count-display', `${countActive}/${countAll}`);
    }

    /**
     * Push Single Account to RouterOS via AJAX
     */
    function handleSingleUserAdd(e) {
        e.preventDefault();

        const submitBtn = document.getElementById('submit-btn');
        const spinner = document.getElementById('spinner');
        const btnText = document.getElementById('btn-text');

        // Loading states
        if (submitBtn) submitBtn.disabled = true;
        if (spinner) spinner.classList.remove('hidden');
        safeSetInnerText('btn-text', "Mengirim...");

        const formData = new FormData();
        const type = document.getElementById('user-type').value;
        const name = document.getElementById('user-name').value.trim();
        const pass = document.getElementById('user-pass').value.trim();
        const profile = document.getElementById('user-profile').value;
        const status = document.getElementById('user-status').value;

        formData.append('type', type);
        formData.append('name', name);
        formData.append('password', pass);
        formData.append('profile', profile);
        formData.append('status', status);

        if(type === 'hotspot') {
            const limitUptimeEl = document.getElementById('user-limit-uptime');
            const limitBytesEl = document.getElementById('user-limit-bytes');
            formData.append('limit_uptime', limitUptimeEl ? limitUptimeEl.value.trim() : '');
            formData.append('limit_bytes', limitBytesEl ? limitBytesEl.value.trim() : '');
        } else if(type === 'ppp') {
            formData.append('local_ip', document.getElementById('ppp-local-ip').value.trim());
            formData.append('remote_ip', document.getElementById('ppp-remote-ip').value.trim());
        } else if(type === 'system') {
            formData.append('allowed_ip', document.getElementById('sys-allowed-ip').value.trim());
        }

        fetch('?api_action=add_user', {
            method: 'POST',
            body: formData
        })
        .then(async res => {
            const text = await res.text();
            try {
                return JSON.parse(text);
            } catch(e) {
                throw new Error(text);
            }
        })
        .then(data => {
            if (submitBtn) submitBtn.disabled = false;
            if (spinner) spinner.classList.add('hidden');
            safeSetInnerText('btn-text', "Push ke Router");

            if (data.success) {
                showToast('Sukses Tambah User', `User "${name}" baru berhasil di-push ke RouterOS!`, 'success');
                clearForm();
                loadUsersFromRouter();
            } else {
                showToast('Router Gagal', data.error, 'error');
            }
        })
        .catch(err => {
            if (submitBtn) submitBtn.disabled = false;
            if (spinner) spinner.classList.add('hidden');
            safeSetInnerText('btn-text', "Push ke Router");
            showToast('Koneksi Error', 'Terjadi gangguan koneksi API.', 'error');
        });
    }

    /**
     * Delete active account row
     */
    function deleteUser(id, userName, type) {
        if (!confirm(`Apakah Anda yakin ingin menghapus user "${userName}" dari ${type.toUpperCase()}?`)) {
            return;
        }

        const formData = new FormData();
        formData.append('id', id);
        formData.append('type', type);

        fetch('?api_action=delete_user', {
            method: 'POST',
            body: formData
        })
        .then(async res => {
            const text = await res.text();
            try {
                return JSON.parse(text);
            } catch(e) {
                throw new Error(text);
            }
        })
        .then(data => {
            if (data.success) {
                showToast('Berhasil Dihapus', `User "${userName}" sukses didelete dari router.`, 'info');
                selectedUserIds.delete(id);
                loadUsersFromRouter();
            } else {
                showToast('Gagal Menghapus', data.error, 'error');
            }
        })
        .catch(err => {
            showToast('Error Koneksi', 'Komunikasi dengan Router terputus.', 'error');
        });
    }

    /**
     * Bulk Delete selected accounts
     */
    async function bulkDelete() {
        if (selectedUserIds.size === 0) {
            showToast('Tidak ada pilihan', 'Silakan centang beberapa user terlebih dahulu.', 'error');
            return;
        }

        if (!confirm(`Apakah Anda yakin ingin menghapus ${selectedUserIds.size} user terpilih?`)) {
            return;
        }

        let successCount = 0;
        let failCount = 0;
        const errorMessages = [];

        for (const userId of selectedUserIds) {
            const userObj = users.find(u => u.id === userId);
            if (!userObj) continue;

            const formData = new FormData();
            formData.append('id', userObj.id);
            formData.append('type', userObj.type);

            try {
                const response = await fetch('?api_action=delete_user', { method: 'POST', body: formData });
                const text = await response.text();
                const result = JSON.parse(text);
                if (result.success) {
                    successCount++;
                } else {
                    failCount++;
                    errorMessages.push(`${userObj.name}: ${result.error || 'Tidak diketahui'}`);
                }
            } catch (e) {
                failCount++;
                errorMessages.push(`${userObj.name}: ${e.message}`);
            }
        }

        selectedUserIds.clear();
        document.getElementById('select-all').checked = false;
        let summary = `Berhasil menghapus ${successCount} user.`;
        if (failCount > 0) {
            summary += ` Gagal: ${failCount}`;
            if (errorMessages.length > 0) {
                summary += ` (${errorMessages[0]})`;
            }
        }
        showToast('Tindakan Selesai', summary, 'info');
        loadUsersFromRouter();
    }

    /**
     * Toggle status (Enable/Disable) dynamically on the router
     */
    async function bulkStatusChange(newStatus) {
        if (selectedUserIds.size === 0) {
            showToast('Tidak ada pilihan', 'Silakan centang beberapa user terlebih dahulu.', 'error');
            return;
        }

        let successCount = 0;
        let failCount = 0;
        const errorMessages = [];

        for (const userId of selectedUserIds) {
            const userObj = users.find(u => u.id === userId);
            if (!userObj) continue;

            const formData = new FormData();
            formData.append('id', userObj.id);
            formData.append('type', userObj.type);
            formData.append('status', newStatus);
            formData.append('name', userObj.name);
            formData.append('password', userObj.pass || '');
            formData.append('profile', userObj.profile || '');

            try {
                const response = await fetch('?api_action=set_status', { method: 'POST', body: formData });
                const text = await response.text();
                const result = JSON.parse(text);
                if (result.success) {
                    successCount++;
                } else {
                    failCount++;
                    errorMessages.push(`${userObj.name}: ${result.error || 'Tidak diketahui'}`);
                }
            } catch (e) {
                failCount++;
                errorMessages.push(`${userObj.name}: ${e.message}`);
            }
        }

        selectedUserIds.clear();
        document.getElementById('select-all').checked = false;
        let summary = `Berhasil mengubah ${successCount} user ke ${newStatus.toUpperCase()}.`;
        if (failCount > 0) {
            summary += ` Gagal: ${failCount}`;
            if (errorMessages.length > 0) {
                summary += ` (${errorMessages[0]})`;
            }
        }
        showToast('Status Diperbarui', summary, successCount > 0 ? 'success' : 'error');
        loadUsersFromRouter();
    }

    /**
     * Checkbox trackers
     */
    function toggleSelectUser(userId) {
        if(selectedUserIds.has(userId)) {
            selectedUserIds.delete(userId);
        } else {
            selectedUserIds.add(userId);
        }
        updateStatistics();
    }

    function toggleSelectAll(isChecked) {
        const filtered = getFilteredUsers();
        const start = (currentPage - 1) * itemsPerPage;
        const end = start + itemsPerPage;
        const pageUsers = filtered.slice(start, end);

        pageUsers.forEach(user => {
            if(isChecked) {
                selectedUserIds.add(user.id);
            } else {
                selectedUserIds.delete(user.id);
            }
        });

        const checkBoxes = document.querySelectorAll('.user-checkbox');
        checkBoxes.forEach(box => box.checked = isChecked);

        updateStatistics();
    }

    /**
     * Clear Forms Helper
     */
    function clearForm() {
        document.getElementById('user-name').value = '';
        document.getElementById('user-pass').value = '';
        const limitUptime = document.getElementById('user-limit-uptime');
        if(limitUptime) limitUptime.value = '';
        const limitBytes = document.getElementById('user-limit-bytes');
        if(limitBytes) limitBytes.value = '';
        const sysAllowed = document.getElementById('sys-allowed-ip');
        if(sysAllowed) sysAllowed.value = '';
    }

    /**
     * Search parameters
     */
    function handleSearch(val) {
        searchQuery = val.toLowerCase();
        currentPage = 1;
        renderUserTable();
    }

    function getFilteredUsers() {
        return users.filter(user => {
            const matchesTab = currentDbTab === 'all' || user.type === currentDbTab;
            const matchesSearch = 
                user.name.toLowerCase().includes(searchQuery) ||
                user.profile.toLowerCase().includes(searchQuery) ||
                user.status.toLowerCase().includes(searchQuery) ||
                user.type.toLowerCase().includes(searchQuery);

            return matchesTab && matchesSearch;
        });
    }

    /**
     * Client-Side Pagination handling
     */
    function changePage(direction) {
        const totalItems = getFilteredUsers().length;
        const maxPages = Math.ceil(totalItems / itemsPerPage) || 1;
        const targetPage = currentPage + direction;

        if (targetPage >= 1 && targetPage <= maxPages) {
            currentPage = targetPage;
            renderUserTable();
        }
    }

    /**
     * Render HTML rows using retrieved MikroTik data
     */
    function renderUserTable() {
        const tableBody = document.getElementById('user-table-body');
        const emptyView = document.getElementById('no-users-view');
        tableBody.innerHTML = '';

        const filtered = getFilteredUsers();
        const totalItems = filtered.length;
        const maxPages = Math.ceil(totalItems / itemsPerPage) || 1;

        if(currentPage > maxPages) currentPage = maxPages;

        const start = (currentPage - 1) * itemsPerPage;
        const end = start + itemsPerPage;
        const pageUsers = filtered.slice(start, end);

        if(pageUsers.length === 0) {
            emptyView.classList.remove('hidden');
        } else {
            emptyView.classList.add('hidden');
        }

        pageUsers.forEach(user => {
            const isChecked = selectedUserIds.has(user.id);
            const statusBadge = user.status === 'Active' 
                ? '<span class="px-2 py-1 inline-flex text-[10px] leading-5 font-semibold rounded-full bg-emerald-100 text-emerald-800">Active</span>'
                : '<span class="px-2 py-1 inline-flex text-[10px] leading-5 font-semibold rounded-full bg-gray-100 text-gray-500">Disabled</span>';

            let limitDetails = '-';
            if(user.limitUptime || user.limitBytes) {
                limitDetails = `${user.limitUptime || 'No limit'} / ${user.limitBytes || 'No Limit'}`;
            }

            const row = document.createElement('tr');
            row.className = `hover:bg-gray-50/70 border-b border-gray-100 transition-colors leading-tight ${isChecked ? 'bg-blue-50/20' : ''}`;
            row.innerHTML = `
                <td class="px-2 py-1 text-center">
                    <input type="checkbox" ${isChecked ? 'checked' : ''} class="user-checkbox rounded text-mikrotik-500 focus:ring-mikrotik-500">
                </td>
                <td class="px-2 py-1 font-semibold text-gray-900 font-mono">${user.name}</td>
                <td class="px-2 py-1"><span class="bg-gray-100 text-gray-700 px-1 py-0.5 rounded font-mono text-[9px]">${user.profile}</span></td>
                <td class="px-2 py-1 text-gray-500 font-mono text-[9px]">${limitDetails}</td>
                <td class="px-2 py-1">${statusBadge}</td>
                <td class="px-2 py-1 text-right">
                    <button type="button" class="delete-user-btn text-rose-500 hover:text-rose-700 hover:bg-rose-50 p-1 rounded transition-all" title="Hapus User">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                    </button>
                </td>
            `;
            tableBody.appendChild(row);

            const checkbox = row.querySelector('.user-checkbox');
            if (checkbox) {
                checkbox.addEventListener('change', () => toggleSelectUser(user.id));
            }

            const deleteBtn = row.querySelector('.delete-user-btn');
            if (deleteBtn) {
                deleteBtn.addEventListener('click', () => deleteUser(user.id, user.name, user.type));
            }
        });

        safeSetInnerText('showing-entries-label', `Menampilkan ${pageUsers.length} dari ${totalItems} user`);
        safeSetInnerText('pagination-info', `Hal ${currentPage} dari ${maxPages}`);
    }

    /**
     * Setup Responsive Real-Time Canvas Graph
     */
    function initTrafficChart() {
        canvas = document.getElementById('traffic-canvas');
        ctx = canvas.getContext('2d');
        resizeCanvas();
        window.addEventListener('resize', resizeCanvas);
    }

    function resizeCanvas() {
        if(canvas) {
            canvas.width = canvas.parentElement.clientWidth;
            canvas.height = 96;
            drawTrafficGraph();
        }
    }

    function drawTrafficGraph() {
        if(!ctx) return;
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        
        ctx.strokeStyle = '#334155';
        ctx.lineWidth = 0.5;
        for(let i = 0; i < canvas.height; i += 24) {
            ctx.beginPath();
            ctx.moveTo(0, i);
            ctx.lineTo(canvas.width, i);
            ctx.stroke();
        }

        ctx.strokeStyle = '#10b981';
        ctx.lineWidth = 1.5;
        ctx.beginPath();

        const spacing = canvas.width / (trafficPoints.length - 1);
        for(let j = 0; j < trafficPoints.length; j++) {
            const x = j * spacing;
            const y = canvas.height - (trafficPoints[j] / 100 * (canvas.height - 10)) - 5;
            
            if(j === 0) ctx.moveTo(x, y);
            else ctx.lineTo(x, y);
        }
        ctx.stroke();

        ctx.fillStyle = 'rgba(16, 185, 129, 0.1)';
        ctx.lineTo(canvas.width, canvas.height);
        ctx.lineTo(0, canvas.height);
        ctx.closePath();
        ctx.fill();
    }

    /**
     * Load dynamic traffic byte data from WAN interface
     */
    function loadLiveTrafficRates() {
        fetch('?api_action=get_traffic')
            .then(async res => {
                const text = await res.text();
                try {
                    return JSON.parse(text);
                } catch(e) {
                    throw new Error(text);
                }
            })
            .then(data => {
                if (data.success) {
                    const now = Date.now();
                    const secondsPassed = (now - lastCheckTime) / 1000;
                    
                    if (lastTxBytes > 0 && secondsPassed > 0) {
                        const txDiff = data.tx_bytes - lastTxBytes;
                        const rxDiff = data.rx_bytes - lastRxBytes;

                        // Convert bytes to Megabits per second (Mbps)
                        const txMbps = ((txDiff * 8) / (1024 * 1024) / secondsPassed).toFixed(2);
                        const rxMbps = ((rxDiff * 8) / (1024 * 1024) / secondsPassed).toFixed(2);

                        safeSetInnerText('live-bitrate', `TX: ${txMbps} Mbps | RX: ${rxMbps} Mbps (${data.interface_name})`);

                        // Push value normalized for representation in 0-100 visual scale
                        trafficPoints.shift();
                        trafficPoints.push(Math.min(100, Math.max(5, parseFloat(txMbps) * 2)));
                        drawTrafficGraph();
                    }

                    lastTxBytes = data.tx_bytes;
                    lastRxBytes = data.rx_bytes;
                    lastCheckTime = now;
                }
            })
            .catch(err => {
                console.error("Traffic rates fetch error: ", err);
            });
    }

    /**
     * Toggles the connection parameters modal popup
     */
    function toggleSettingsModal() {
        const modal = document.getElementById('settings-modal');
        const content = document.getElementById('settings-modal-content');
        if (modal.classList.contains('hidden')) {
            modal.classList.remove('hidden');
            setTimeout(() => {
                content.classList.remove('scale-95');
                content.classList.add('scale-100');
            }, 10);
        } else {
            content.classList.remove('scale-100');
            content.classList.add('scale-95');
            setTimeout(() => {
                modal.classList.add('hidden');
            }, 150);
        }
    }
</script>

<script>
    // Register Service Worker
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('/service-worker.js')
            .then(() => console.log('Service Worker registered'))
            .catch(err => console.warn('SW registration failed:', err));
    }

    // beforeinstallprompt handling for custom install button
    let deferredPrompt;
    const installBtn = document.getElementById('pwa-install-btn');

    window.addEventListener('beforeinstallprompt', (e) => {
        e.preventDefault();
        deferredPrompt = e;
        if (installBtn) {
            installBtn.style.display = 'block';
            installBtn.addEventListener('click', async () => {
                installBtn.style.display = 'none';
                deferredPrompt.prompt();
                const choice = await deferredPrompt.userChoice;
                deferredPrompt = null;
                console.log('User choice', choice.outcome);
            });
        }
    });

    window.addEventListener('appinstalled', () => {
        console.log('PWA installed');
        if (installBtn) installBtn.style.display = 'none';
    });

</script>

</body>
</html>