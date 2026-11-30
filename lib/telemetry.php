<?php
if (!isset($_SERVER['DOCUMENT_ROOT']) || empty($_SERVER['DOCUMENT_ROOT'])) {
    $_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
}
require_once __DIR__ . '/global-settings.php';
require_once __DIR__ . '/system.php';

class TelemetryManager {

    /**
     * Get or generate a persistent anonymous UUID v4 for this OSBal installation
     */
    public static function getInstanceId() {
        $file = config::getConfigDir() . config::instanceFile;
        if (file_exists($file)) {
            $data = json_decode(@file_get_contents($file), true);
            if (is_array($data) && !empty($data['instance_id'])) {
                return $data['instance_id'];
            }
        }

        // Generate RFC 4122 compliant UUID v4
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40); // set version to 0100
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80); // set bits 6-7 to 10
        $uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));

        $data = [
            'instance_id' => $uuid,
            'created_at' => time()
        ];
        @file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
        return $uuid;
    }

    /**
     * Check if anonymous telemetry is enabled (default true: opt-out)
     */
    public static function isEnabled() {
        $file = config::getConfigDir() . config::telemetryFile;
        if (file_exists($file)) {
            $data = json_decode(@file_get_contents($file), true);
            if (is_array($data) && isset($data['enabled'])) {
                return (bool)$data['enabled'];
            }
        }
        return true; // Default opt-out
    }

    /**
     * Enable or disable telemetry
     */
    public static function setEnabled($enabled) {
        $file = config::getConfigDir() . config::telemetryFile;
        $data = [];
        if (file_exists($file)) {
            $data = json_decode(@file_get_contents($file), true) ?: [];
        }
        $data['enabled'] = (bool)$enabled;
        $data['updated_at'] = time();
        @file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
        return true;
    }

    /**
     * Get telemetry destination endpoint
     */
    public static function getEndpoint() {
        $file = config::getConfigDir() . config::telemetryFile;
        if (file_exists($file)) {
            $data = json_decode(@file_get_contents($file), true);
            if (is_array($data) && !empty($data['endpoint'])) {
                return $data['endpoint'];
            }
        }
        return config::DEFAULT_TELEMETRY_ENDPOINT;
    }

    /**
     * Assemble anonymous telemetry payload (Strictly NO PII)
     */
    public static function collectPayload() {
        $serviceCount = 0;
        $servicesFile = config::getConfigDir() . config::lbServices;
        if (file_exists($servicesFile)) {
            $srv = json_decode(@file_get_contents($servicesFile), true);
            if (is_array($srv)) {
                $serviceCount = count($srv);
            }
        }

        $haEnabled = false;
        $haFile = config::getConfigDir() . config::haPartner;
        if (file_exists($haFile)) {
            $ha = json_decode(@file_get_contents($haFile), true);
            if (is_array($ha) && !empty($ha['enabled'])) {
                $haEnabled = true;
            }
        }

        $uptimeDays = 0;
        if (file_exists('/proc/uptime')) {
            $uptimeContent = @file_get_contents('/proc/uptime');
            if ($uptimeContent !== false) {
                $uptimeSeconds = floatval(explode(' ', trim($uptimeContent))[0]);
                $uptimeDays = round($uptimeSeconds / 86400, 1);
            }
        }

        return [
            'instance_id' => self::getInstanceId(),
            'version' => config::VERSION,
            'deployment_mode' => ApplianceSystem::isSandbox() ? 'sandbox' : 'production',
            'os_family' => defined('PHP_OS_FAMILY') ? PHP_OS_FAMILY : PHP_OS,
            'architecture' => php_uname('m'),
            'php_version' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
            'uptime_days' => $uptimeDays,
            'service_count' => $serviceCount,
            'ha_enabled' => $haEnabled,
            'timestamp' => time()
        ];
    }

    /**
     * Send heartbeat to telemetry endpoint (throttled to once per 24 hours)
     */
    public static function sendHeartbeat($force = false) {
        if (!self::isEnabled()) {
            return ['status' => 'disabled'];
        }

        $stateFile = config::getConfigDir() . 'telemetry_state.json';
        $currentTime = time();
        $cacheDuration = 86400; // 24 hours

        if (!$force && file_exists($stateFile)) {
            $state = json_decode(@file_get_contents($stateFile), true);
            if (is_array($state) && isset($state['last_sent']) && ($currentTime - $state['last_sent']) < $cacheDuration) {
                return ['status' => 'throttled', 'last_sent' => $state['last_sent']];
            }
        }

        $payload = self::collectPayload();
        $jsonPayload = json_encode($payload);
        $endpoint = self::getEndpoint();
        $success = false;
        $httpCode = 0;

        // Dispatch via cURL with 2s non-blocking timeout
        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $endpoint);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonPayload);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Content-Type: application/json',
                'User-Agent: OSBal-Telemetry/' . config::VERSION
            ]);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 2);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if (is_resource($ch)) {
                curl_close($ch);
            }
            if ($httpCode >= 200 && $httpCode < 300) {
                $success = true;
            }
        }

        // Fallback to stream context if cURL failed or was unavailable
        if (!$success) {
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => "Content-Type: application/json\r\n" .
                                "User-Agent: OSBal-Telemetry/" . config::VERSION . "\r\n",
                    'content' => $jsonPayload,
                    'timeout' => 2
                ]
            ]);
            $res = @file_get_contents($endpoint, false, $ctx);
            if ($res !== false) {
                $success = true;
                $httpCode = 200;
            }
        }

        // Always record attempt time to enforce 24-hour rate-limit
        $stateData = [
            'last_sent' => $currentTime,
            'last_status' => $httpCode,
            'success' => $success
        ];
        @file_put_contents($stateFile, json_encode($stateData), LOCK_EX);

        return [
            'status' => $success ? 'sent' : 'failed',
            'code' => $httpCode,
            'instance_id' => $payload['instance_id']
        ];
    }
}
