<?php
/*
 * WireviewConfig.php - Device configuration read/write for WireView Pro II
 *
 * GET  → returns JSON with parsed device config
 * POST → writes modified config fields back to device
 *
 * The WireView is picked by chip UID: ?device=<UID> on GET, "device" in the
 * POST body. Without one the primary WireView is used; a UID that is no
 * longer attached is refused, so a write never lands on another unit.
 *
 * Config is read/written as a hex blob via wireviewctl.
 * We parse known fields at fixed byte offsets matching the firmware struct layout.
 * The full blob is preserved on write so unknown/reserved bytes are untouched.
 */

require_once __DIR__ . '/WireviewHwmon.php';

header('Content-Type: application/json');

// Config size in bytes => config version. The offsets below are the WireView
// Pro II's; the WireView II has a 52-byte config of its own, which this page
// neither shows nor writes.
const WIREVIEW_PRO2_CONFIG_SIZES = [72 => 0, 74 => 1, 96 => 2];
const WIREVIEW_II_CONFIG_SIZE = 52;
const WIREVIEW_II_MESSAGE = 'The settings of a WireView II cannot be edited here yet. '
    . 'Its readings and fault alerts work, and "wireviewctl clear-faults" in a terminal clears its faults.';

// Byte offsets for device config struct (matches firmware with natural alignment)
// Common to both V0 and V1
define('OFF_CRC',                     0);  // uint16 LE
define('OFF_VERSION',                 2);  // uint8
define('OFF_FRIENDLY_NAME',           3);  // byte[32]
// padding at 35
define('OFF_FAN_MODE',               36);  // uint8
define('OFF_FAN_TEMP_SOURCE',        37);  // uint8
define('OFF_FAN_DUTY_MIN',           38);  // uint8
define('OFF_FAN_DUTY_MAX',           39);  // uint8
define('OFF_FAN_TEMP_MIN',           40);  // int16 LE (0.1°C)
define('OFF_FAN_TEMP_MAX',           42);  // int16 LE (0.1°C)
define('OFF_BACKLIGHT_DUTY',         44);  // uint8
// padding at 45
define('OFF_FAULT_DISPLAY_ENABLE',   46);  // uint16 LE bitmask
define('OFF_FAULT_BUZZER_ENABLE',    48);  // uint16 LE bitmask
define('OFF_FAULT_SOFT_POWER_ENABLE',50);  // uint16 LE bitmask
define('OFF_FAULT_HARD_POWER_ENABLE',52);  // uint16 LE bitmask
define('OFF_TS_FAULT_THRESHOLD',     54);  // int16 LE (0.1°C)
define('OFF_OCP_FAULT_THRESHOLD',    56);  // uint8 (A)
define('OFF_WIRE_OCP_FAULT_THRESHOLD',57); // uint8 (0.1A)
define('OFF_OPP_FAULT_THRESHOLD',    58);  // uint16 LE (W)
define('OFF_CURRENT_IMBALANCE_THRESHOLD', 60); // uint8 (%)
define('OFF_CURRENT_IMBALANCE_MIN_LOAD',  61); // uint8 (A)
define('OFF_SHUTDOWN_WAIT_TIME',     62);  // uint8 (s)
define('OFF_LOGGING_INTERVAL',       63);  // uint8 (s)

// V0-specific UI offsets (config_version=0)
define('OFF_V0_CURRENT_SCALE',       64);
define('OFF_V0_POWER_SCALE',         65);
define('OFF_V0_THEME',               66);
define('OFF_V0_DISPLAY_ROTATION',    67);
define('OFF_V0_TIMEOUT_MODE',        68);
define('OFF_V0_CYCLE_SCREENS',       69);
define('OFF_V0_CYCLE_TIME',          70);
define('OFF_V0_TIMEOUT',             71);

// V1-specific offsets (config_version=1, adds Average field)
define('OFF_V1_AVERAGE',             64);
define('OFF_V1_CURRENT_SCALE',       65);
define('OFF_V1_POWER_SCALE',         66);
define('OFF_V1_THEME',               67);
define('OFF_V1_DISPLAY_ROTATION',    68);
define('OFF_V1_TIMEOUT_MODE',        69);
define('OFF_V1_CYCLE_SCREENS',       70);
define('OFF_V1_CYCLE_TIME',          71);
define('OFF_V1_TIMEOUT',             72);

// V2-specific offsets (config_version=2, UiConfigStructV2 with colors)
define('OFF_V2_AVERAGE',             64);  // uint8
// 3 bytes padding at 65-67
define('OFF_V2_DEFAULT_SCREEN',      68);  // uint8
define('OFF_V2_CURRENT_SCALE',       69);  // uint8
define('OFF_V2_POWER_SCALE',         70);  // uint8
define('OFF_V2_DISPLAY_ROTATION',    71);  // uint8
define('OFF_V2_TIMEOUT_MODE',        72);  // uint8
define('OFF_V2_CYCLE_SCREENS',       73);  // uint8
define('OFF_V2_CYCLE_TIME',          74);  // uint8
define('OFF_V2_TIMEOUT',             75);  // uint8
define('OFF_V2_PRIMARY_COLOR',       76);  // uint32 LE (ARGB)
define('OFF_V2_SECONDARY_COLOR',     80);  // uint32 LE (ARGB)
define('OFF_V2_HIGHLIGHT_COLOR',     84);  // uint32 LE (ARGB)
define('OFF_V2_BACKGROUND_COLOR',    88);  // uint32 LE (ARGB)
define('OFF_V2_BACKGROUND_BITMAP_ID',92);  // uint8
define('OFF_V2_FAN_BITMAP_ID',       93);  // uint8
define('OFF_V2_DISPLAY_INVERSION',   94);  // uint8

// Enum labels
$ENUMS = [
    'fan_mode'       => ['Curve', 'Fixed'],
    'temp_source'    => ['Onboard In', 'Onboard Out', 'External 1', 'External 2', 'Max'],
    'current_scale'  => ['5A', '10A', '15A', '20A'],
    'power_scale'    => ['Auto', '300W', '600W'],
    'theme'          => ['TG1', 'TG2', 'TG3'],
    'display_rotation' => ['0°', '180°'],
    'timeout_mode'   => ['Static', 'Cycle', 'Sleep'],
    // Averaging windows; firmware v05 adds the last two
    'average'        => ['22 ms', '44 ms', '89 ms', '177 ms', '354 ms', '709 ms', '1.4 s', '2.8 s', '5.7 s'],
    'default_screen' => ['Main', 'Simple', 'Current', 'Temp', 'Status'],
];

// Fault type bit positions
$FAULT_BITS = [
    0 => 'Over-Temp (Chip)',
    1 => 'Over-Temp (Sensor)',
    2 => 'Over-Current',
    3 => 'Wire Over-Current',
    4 => 'Over-Power',
    5 => 'Current Imbalance',
];

// Screen bitmask for cycle mode
$SCREEN_BITS = [
    0 => 'Main',
    1 => 'Simple',
    2 => 'Current',
    3 => 'Temp',
    4 => 'Status',
];


if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Unraid's webGui ajaxPrefilter appends "&csrf_token=..." to every jQuery
    // POST body, corrupting JSON - strip it before parsing.
    $raw = file_get_contents('php://input');
    $amp = strpos($raw, '&csrf_token=');
    if ($amp !== false) $raw = substr($raw, 0, $amp);
    $input = json_decode($raw, true);
    if (!is_array($input)) {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Bad request body (not JSON)']);
        exit;
    }
    $WV_DEVICE = resolveDevice($input['device'] ?? null);
    if (isset($input['nvm'])) {
        handleNvm($input['nvm']);
    } elseif (isset($input['clear_faults'])) {
        handleClearFaults();
    } else {
        handleWrite($input);
    }
} else {
    $WV_DEVICE = resolveDevice($_GET['device'] ?? null);
    handleRead();
}


/** The WireView a request is for (see the header comment); exits with an error when it is gone. */
function resolveDevice($uid): ?array {
    $uid = is_string($uid) ? trim($uid) : '';
    $dev = findWireviewDevice($uid);
    if ($uid !== '' && ($dev === null || $dev['uid'] === null || strcasecmp($dev['uid'], $uid) !== 0)) {
        echo json_encode(['error' => 'That WireView is no longer attached. Reload the page.']);
        exit;
    }
    return $dev;
}


function handleNvm(string $cmd) {
    $allowed = ['load', 'store', 'reset', 'load-cal', 'store-cal', 'load-cal-factory'];
    if (!in_array($cmd, $allowed, true)) {
        echo json_encode(['error' => 'Invalid NVM command']);
        return;
    }
    global $WV_DEVICE;
    $output = trim((string)shell_exec(wireviewctlCommand($WV_DEVICE, 'nvm ' . escapeshellarg($cmd)) . ' 2>&1'));
    echo json_encode(['success' => true, 'message' => "NVM $cmd: $output"]);
}


function handleClearFaults() {
    global $WV_DEVICE;
    $output = trim((string)shell_exec(wireviewctlCommand($WV_DEVICE, 'clear-faults') . ' 2>&1'));
    echo json_encode(['success' => true, 'message' => $output]);
}


function handleRead() {
    global $ENUMS, $FAULT_BITS, $SCREEN_BITS, $WV_DEVICE;

    $hex = trim((string)shell_exec(wireviewctlCommand($WV_DEVICE, 'read-config') . ' 2>/dev/null'));
    if (strlen($hex) === 2 * WIREVIEW_II_CONFIG_SIZE) {
        echo json_encode(['error' => WIREVIEW_II_MESSAGE]);
        return;
    }
    if (empty($hex) || strlen($hex) < 140) {
        echo json_encode(['error' => 'Failed to read config from device']);
        return;
    }

    // wireviewctl outputs hex to stdout, config_version to stderr
    // Parse the config version from wireviewctl info
    $info = trim((string)shell_exec(wireviewctlCommand($WV_DEVICE, 'info') . ' 2>/dev/null'));
    $configVersion = 0;
    if (preg_match('/config_version:\s*(\d+)/', $info, $m)) {
        $configVersion = (int)$m[1];
    }
    $firmwareVersion = 0;
    if (preg_match('/^firmware:\s*(\d+)/m', $info, $m)) {
        $firmwareVersion = (int)$m[1];
    }

    $bytes = hex2bytes($hex);
    if ($bytes === null) {
        echo json_encode(['error' => 'Invalid hex data from device']);
        return;
    }

    $nbytes = count($bytes);
    // Auto-detect config version from size if mismatch
    $sizeMap = WIREVIEW_PRO2_CONFIG_SIZES;
    if (isset($sizeMap[$nbytes]) && $sizeMap[$nbytes] != $configVersion) {
        $configVersion = $sizeMap[$nbytes];
    }

    $result = ['config_version' => $configVersion, 'raw_hex' => $hex, 'device' => $WV_DEVICE['uid'] ?? null, 'config' => []];
    $cfg = &$result['config'];

    // Parse common fields
    $cfg['friendly_name'] = parseString($bytes, OFF_FRIENDLY_NAME, 32);

    // Fan
    $cfg['fan_mode']        = u8($bytes, OFF_FAN_MODE);
    $cfg['fan_temp_source'] = u8($bytes, OFF_FAN_TEMP_SOURCE);
    $cfg['fan_duty_min']    = u8($bytes, OFF_FAN_DUTY_MIN);
    $cfg['fan_duty_max']    = u8($bytes, OFF_FAN_DUTY_MAX);
    $cfg['fan_temp_min']    = round(s16le($bytes, OFF_FAN_TEMP_MIN) / 10.0, 1);
    $cfg['fan_temp_max']    = round(s16le($bytes, OFF_FAN_TEMP_MAX) / 10.0, 1);

    // Display
    $cfg['backlight_duty'] = u8($bytes, OFF_BACKLIGHT_DUTY);

    // Fault response bitmasks
    $cfg['fault_display_enable']    = u16le($bytes, OFF_FAULT_DISPLAY_ENABLE);
    $cfg['fault_buzzer_enable']     = u16le($bytes, OFF_FAULT_BUZZER_ENABLE);
    $cfg['fault_soft_power_enable'] = u16le($bytes, OFF_FAULT_SOFT_POWER_ENABLE);
    $cfg['fault_hard_power_enable'] = u16le($bytes, OFF_FAULT_HARD_POWER_ENABLE);

    // Protection thresholds
    $cfg['ts_fault_threshold']  = round(s16le($bytes, OFF_TS_FAULT_THRESHOLD) / 10.0, 1);
    $cfg['ocp_fault_threshold'] = u8($bytes, OFF_OCP_FAULT_THRESHOLD);
    $cfg['wire_ocp_fault_threshold'] = round(u8($bytes, OFF_WIRE_OCP_FAULT_THRESHOLD) / 10.0, 1);
    $cfg['opp_fault_threshold'] = u16le($bytes, OFF_OPP_FAULT_THRESHOLD);
    $cfg['current_imbalance_threshold'] = u8($bytes, OFF_CURRENT_IMBALANCE_THRESHOLD);
    $cfg['current_imbalance_min_load']  = u8($bytes, OFF_CURRENT_IMBALANCE_MIN_LOAD);
    $cfg['shutdown_wait_time']  = u8($bytes, OFF_SHUTDOWN_WAIT_TIME);
    $cfg['logging_interval']    = u8($bytes, OFF_LOGGING_INTERVAL);

    // Version-dependent UI fields
    if ($configVersion == 2) {
        $cfg['average']          = u8($bytes, OFF_V2_AVERAGE);
        $cfg['default_screen']   = u8($bytes, OFF_V2_DEFAULT_SCREEN);
        $cfg['current_scale']    = u8($bytes, OFF_V2_CURRENT_SCALE);
        $cfg['power_scale']      = u8($bytes, OFF_V2_POWER_SCALE);
        $cfg['theme']            = null; // replaced by individual colors in V2
        $cfg['display_rotation'] = u8($bytes, OFF_V2_DISPLAY_ROTATION);
        $cfg['timeout_mode']     = u8($bytes, OFF_V2_TIMEOUT_MODE);
        $cfg['cycle_screens']    = u8($bytes, OFF_V2_CYCLE_SCREENS);
        $cfg['cycle_time']       = u8($bytes, OFF_V2_CYCLE_TIME);
        $cfg['timeout']          = u8($bytes, OFF_V2_TIMEOUT);
        $cfg['primary_color']    = argb2hex(u32le($bytes, OFF_V2_PRIMARY_COLOR));
        $cfg['secondary_color']  = argb2hex(u32le($bytes, OFF_V2_SECONDARY_COLOR));
        $cfg['highlight_color']  = argb2hex(u32le($bytes, OFF_V2_HIGHLIGHT_COLOR));
        $cfg['background_color'] = argb2hex(u32le($bytes, OFF_V2_BACKGROUND_COLOR));
        $cfg['display_inversion']= u8($bytes, OFF_V2_DISPLAY_INVERSION);
    } elseif ($configVersion == 1) {
        $cfg['average']          = u8($bytes, OFF_V1_AVERAGE);
        $cfg['default_screen']   = null;
        $cfg['current_scale']    = u8($bytes, OFF_V1_CURRENT_SCALE);
        $cfg['power_scale']      = u8($bytes, OFF_V1_POWER_SCALE);
        $cfg['theme']            = u8($bytes, OFF_V1_THEME);
        $cfg['display_rotation'] = u8($bytes, OFF_V1_DISPLAY_ROTATION);
        $cfg['timeout_mode']     = u8($bytes, OFF_V1_TIMEOUT_MODE);
        $cfg['cycle_screens']    = u8($bytes, OFF_V1_CYCLE_SCREENS);
        $cfg['cycle_time']       = u8($bytes, OFF_V1_CYCLE_TIME);
        $cfg['timeout']          = u8($bytes, OFF_V1_TIMEOUT);
    } else {
        $cfg['average']          = null; // not available in V0
        $cfg['default_screen']   = null;
        $cfg['current_scale']    = u8($bytes, OFF_V0_CURRENT_SCALE);
        $cfg['power_scale']      = u8($bytes, OFF_V0_POWER_SCALE);
        $cfg['theme']            = u8($bytes, OFF_V0_THEME);
        $cfg['display_rotation'] = u8($bytes, OFF_V0_DISPLAY_ROTATION);
        $cfg['timeout_mode']     = u8($bytes, OFF_V0_TIMEOUT_MODE);
        $cfg['cycle_screens']    = u8($bytes, OFF_V0_CYCLE_SCREENS);
        $cfg['cycle_time']       = u8($bytes, OFF_V0_CYCLE_TIME);
        $cfg['timeout']          = u8($bytes, OFF_V0_TIMEOUT);
    }

    // Include enum labels and fault bit names for the UI. Averaging
    // windows above 1.4 s need firmware v05; older firmware ignores or
    // rejects them, so do not offer them.
    $result['enums'] = $ENUMS;
    if ($firmwareVersion < 5) {
        $result['enums']['average'] = array_slice($ENUMS['average'], 0, 7);
    }
    $result['firmware_version'] = $firmwareVersion;
    $result['fault_bits'] = $FAULT_BITS;
    $result['screen_bits'] = $SCREEN_BITS;

    echo json_encode($result);
}


function handleWrite(?array $input) {
    if (!$input || !isset($input['raw_hex']) || !isset($input['config'])) {
        echo json_encode(['error' => 'Invalid request']);
        return;
    }

    $hex = $input['raw_hex'];
    $cfg = $input['config'];
    $configVersion = $input['config_version'] ?? 0;

    $bytes = hex2bytes($hex);
    if ($bytes === null) {
        echo json_encode(['error' => 'Invalid hex data']);
        return;
    }
    // Pro II offsets only fit a Pro II config.
    if (!isset(WIREVIEW_PRO2_CONFIG_SIZES[count($bytes)])) {
        echo json_encode(['error' => count($bytes) === WIREVIEW_II_CONFIG_SIZE
            ? WIREVIEW_II_MESSAGE : 'Unknown config size: ' . count($bytes) . ' bytes']);
        return;
    }

    // Write common fields
    if (isset($cfg['friendly_name'])) writeString($bytes, OFF_FRIENDLY_NAME, 32, $cfg['friendly_name']);
    if (isset($cfg['fan_mode']))        writeU8($bytes, OFF_FAN_MODE, $cfg['fan_mode']);
    if (isset($cfg['fan_temp_source'])) writeU8($bytes, OFF_FAN_TEMP_SOURCE, $cfg['fan_temp_source']);
    if (isset($cfg['fan_duty_min']))    writeU8($bytes, OFF_FAN_DUTY_MIN, $cfg['fan_duty_min']);
    if (isset($cfg['fan_duty_max']))    writeU8($bytes, OFF_FAN_DUTY_MAX, $cfg['fan_duty_max']);
    if (isset($cfg['fan_temp_min']))    writeS16le($bytes, OFF_FAN_TEMP_MIN, (int)round($cfg['fan_temp_min'] * 10));
    if (isset($cfg['fan_temp_max']))    writeS16le($bytes, OFF_FAN_TEMP_MAX, (int)round($cfg['fan_temp_max'] * 10));
    if (isset($cfg['backlight_duty']))  writeU8($bytes, OFF_BACKLIGHT_DUTY, $cfg['backlight_duty']);

    if (isset($cfg['fault_display_enable']))    writeU16le($bytes, OFF_FAULT_DISPLAY_ENABLE, $cfg['fault_display_enable']);
    if (isset($cfg['fault_buzzer_enable']))     writeU16le($bytes, OFF_FAULT_BUZZER_ENABLE, $cfg['fault_buzzer_enable']);
    if (isset($cfg['fault_soft_power_enable'])) writeU16le($bytes, OFF_FAULT_SOFT_POWER_ENABLE, $cfg['fault_soft_power_enable']);
    if (isset($cfg['fault_hard_power_enable'])) writeU16le($bytes, OFF_FAULT_HARD_POWER_ENABLE, $cfg['fault_hard_power_enable']);

    if (isset($cfg['ts_fault_threshold']))  writeS16le($bytes, OFF_TS_FAULT_THRESHOLD, (int)round($cfg['ts_fault_threshold'] * 10));
    if (isset($cfg['ocp_fault_threshold'])) writeU8($bytes, OFF_OCP_FAULT_THRESHOLD, $cfg['ocp_fault_threshold']);
    if (isset($cfg['wire_ocp_fault_threshold'])) writeU8($bytes, OFF_WIRE_OCP_FAULT_THRESHOLD, (int)round($cfg['wire_ocp_fault_threshold'] * 10));
    if (isset($cfg['opp_fault_threshold'])) writeU16le($bytes, OFF_OPP_FAULT_THRESHOLD, $cfg['opp_fault_threshold']);
    if (isset($cfg['current_imbalance_threshold'])) writeU8($bytes, OFF_CURRENT_IMBALANCE_THRESHOLD, $cfg['current_imbalance_threshold']);
    if (isset($cfg['current_imbalance_min_load']))  writeU8($bytes, OFF_CURRENT_IMBALANCE_MIN_LOAD, $cfg['current_imbalance_min_load']);
    if (isset($cfg['shutdown_wait_time']))  writeU8($bytes, OFF_SHUTDOWN_WAIT_TIME, $cfg['shutdown_wait_time']);
    if (isset($cfg['logging_interval']))    writeU8($bytes, OFF_LOGGING_INTERVAL, $cfg['logging_interval']);

    // Version-dependent UI fields
    if ($configVersion == 2) {
        if (isset($cfg['average']))          writeU8($bytes, OFF_V2_AVERAGE, $cfg['average']);
        if (isset($cfg['default_screen']))   writeU8($bytes, OFF_V2_DEFAULT_SCREEN, $cfg['default_screen']);
        if (isset($cfg['current_scale']))    writeU8($bytes, OFF_V2_CURRENT_SCALE, $cfg['current_scale']);
        if (isset($cfg['power_scale']))      writeU8($bytes, OFF_V2_POWER_SCALE, $cfg['power_scale']);
        if (isset($cfg['display_rotation'])) writeU8($bytes, OFF_V2_DISPLAY_ROTATION, $cfg['display_rotation']);
        if (isset($cfg['timeout_mode']))     writeU8($bytes, OFF_V2_TIMEOUT_MODE, $cfg['timeout_mode']);
        if (isset($cfg['cycle_screens']))    writeU8($bytes, OFF_V2_CYCLE_SCREENS, $cfg['cycle_screens']);
        if (isset($cfg['cycle_time']))       writeU8($bytes, OFF_V2_CYCLE_TIME, $cfg['cycle_time']);
        if (isset($cfg['timeout']))          writeU8($bytes, OFF_V2_TIMEOUT, $cfg['timeout']);
        if (isset($cfg['primary_color']))    writeU32le($bytes, OFF_V2_PRIMARY_COLOR, hex2argb($cfg['primary_color']));
        if (isset($cfg['secondary_color']))  writeU32le($bytes, OFF_V2_SECONDARY_COLOR, hex2argb($cfg['secondary_color']));
        if (isset($cfg['highlight_color']))  writeU32le($bytes, OFF_V2_HIGHLIGHT_COLOR, hex2argb($cfg['highlight_color']));
        if (isset($cfg['background_color'])) writeU32le($bytes, OFF_V2_BACKGROUND_COLOR, hex2argb($cfg['background_color']));
        if (isset($cfg['display_inversion']))writeU8($bytes, OFF_V2_DISPLAY_INVERSION, $cfg['display_inversion']);
    } elseif ($configVersion == 1) {
        if (isset($cfg['average']))          writeU8($bytes, OFF_V1_AVERAGE, $cfg['average']);
        if (isset($cfg['current_scale']))    writeU8($bytes, OFF_V1_CURRENT_SCALE, $cfg['current_scale']);
        if (isset($cfg['power_scale']))      writeU8($bytes, OFF_V1_POWER_SCALE, $cfg['power_scale']);
        if (isset($cfg['theme']))            writeU8($bytes, OFF_V1_THEME, $cfg['theme']);
        if (isset($cfg['display_rotation'])) writeU8($bytes, OFF_V1_DISPLAY_ROTATION, $cfg['display_rotation']);
        if (isset($cfg['timeout_mode']))     writeU8($bytes, OFF_V1_TIMEOUT_MODE, $cfg['timeout_mode']);
        if (isset($cfg['cycle_screens']))    writeU8($bytes, OFF_V1_CYCLE_SCREENS, $cfg['cycle_screens']);
        if (isset($cfg['cycle_time']))       writeU8($bytes, OFF_V1_CYCLE_TIME, $cfg['cycle_time']);
        if (isset($cfg['timeout']))          writeU8($bytes, OFF_V1_TIMEOUT, $cfg['timeout']);
    } else {
        if (isset($cfg['current_scale']))    writeU8($bytes, OFF_V0_CURRENT_SCALE, $cfg['current_scale']);
        if (isset($cfg['power_scale']))      writeU8($bytes, OFF_V0_POWER_SCALE, $cfg['power_scale']);
        if (isset($cfg['theme']))            writeU8($bytes, OFF_V0_THEME, $cfg['theme']);
        if (isset($cfg['display_rotation'])) writeU8($bytes, OFF_V0_DISPLAY_ROTATION, $cfg['display_rotation']);
        if (isset($cfg['timeout_mode']))     writeU8($bytes, OFF_V0_TIMEOUT_MODE, $cfg['timeout_mode']);
        if (isset($cfg['cycle_screens']))    writeU8($bytes, OFF_V0_CYCLE_SCREENS, $cfg['cycle_screens']);
        if (isset($cfg['cycle_time']))       writeU8($bytes, OFF_V0_CYCLE_TIME, $cfg['cycle_time']);
        if (isset($cfg['timeout']))          writeU8($bytes, OFF_V0_TIMEOUT, $cfg['timeout']);
    }

    // Write hex to temp file
    $newHex = bytes2hex($bytes);
    $tmpFile = tempnam('/tmp', 'wvcfg_');
    file_put_contents($tmpFile, $newHex);

    // Write config to device
    global $WV_DEVICE;
    $output = trim((string)shell_exec(wireviewctlCommand($WV_DEVICE, 'write-config ' . escapeshellarg($tmpFile)) . ' 2>&1'));
    unlink($tmpFile);

    if (strpos($output, 'config written') === false) {
        echo json_encode(['error' => 'Failed to write config: ' . $output]);
        return;
    }

    echo json_encode(['success' => true, 'message' => $output]);
}


// --- Helper functions ---

function hex2bytes(string $hex): ?array {
    $hex = preg_replace('/\s+/', '', $hex);
    if (strlen($hex) % 2 !== 0) return null;
    $bytes = [];
    for ($i = 0; $i < strlen($hex); $i += 2) {
        $bytes[] = hexdec(substr($hex, $i, 2));
    }
    return $bytes;
}

function bytes2hex(array $bytes): string {
    $hex = '';
    foreach ($bytes as $b) {
        $hex .= sprintf('%02x', $b & 0xFF);
    }
    return $hex;
}

function u8(array $bytes, int $off): int {
    return $bytes[$off] ?? 0;
}

function u16le(array $bytes, int $off): int {
    return (($bytes[$off] ?? 0) | (($bytes[$off + 1] ?? 0) << 8));
}

function u32le(array $bytes, int $off): int {
    return (($bytes[$off] ?? 0) | (($bytes[$off + 1] ?? 0) << 8)
          | (($bytes[$off + 2] ?? 0) << 16) | (($bytes[$off + 3] ?? 0) << 24));
}

function s16le(array $bytes, int $off): int {
    $v = u16le($bytes, $off);
    return ($v >= 0x8000) ? $v - 0x10000 : $v;
}

function parseString(array $bytes, int $off, int $maxLen): string {
    $s = '';
    for ($i = 0; $i < $maxLen; $i++) {
        $b = $bytes[$off + $i] ?? 0;
        if ($b === 0) break;
        $s .= chr($b);
    }
    return $s;
}

function writeU8(array &$bytes, int $off, int $val): void {
    $bytes[$off] = $val & 0xFF;
}

function writeU16le(array &$bytes, int $off, int $val): void {
    $bytes[$off]     = $val & 0xFF;
    $bytes[$off + 1] = ($val >> 8) & 0xFF;
}

function writeU32le(array &$bytes, int $off, int $val): void {
    $bytes[$off]     = $val & 0xFF;
    $bytes[$off + 1] = ($val >> 8) & 0xFF;
    $bytes[$off + 2] = ($val >> 16) & 0xFF;
    $bytes[$off + 3] = ($val >> 24) & 0xFF;
}

function writeS16le(array &$bytes, int $off, int $val): void {
    if ($val < 0) $val += 0x10000;
    writeU16le($bytes, $off, $val);
}

function writeString(array &$bytes, int $off, int $maxLen, string $val): void {
    for ($i = 0; $i < $maxLen; $i++) {
        $bytes[$off + $i] = ($i < strlen($val)) ? ord($val[$i]) : 0;
    }
}

// Convert ARGB uint32 to #RRGGBB hex string (alpha is always 0xFF)
function argb2hex(int $argb): string {
    return sprintf('#%02x%02x%02x', ($argb >> 16) & 0xFF, ($argb >> 8) & 0xFF, $argb & 0xFF);
}

// Convert #RRGGBB hex string to ARGB uint32 (alpha = 0xFF)
function hex2argb(string $hex): int {
    $hex = ltrim($hex, '#');
    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));
    return (0xFF << 24) | ($r << 16) | ($g << 8) | $b;
}
