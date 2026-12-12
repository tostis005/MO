<?php
/**
 * Plugin Name: EMDO - Protección local de altas
 * Description: Protección conservadora del registro público y métricas agregadas sin servicios externos.
 * Version: 1.0.0
 */
if (!defined('ABSPATH')) { exit; }

define('EMDO_REG_GUARD_VERSION', '1.0.0');

function emdo_rg_token($scope, $now = null) {
    $time = (int) ($now ?? time());
    $payload = $time . '.' . wp_generate_password(24, false, false);
    return $payload . '.' . hash_hmac('sha256', $scope . '|' . $payload, wp_salt('nonce'));
}

function emdo_rg_token_state($scope, $token, $now = null) {
    $now = (int) ($now ?? time());
    if (!is_string($token) || strlen($token) > 160 ||
        !preg_match('/^([0-9]{10})\.([A-Za-z0-9]{24})\.([a-f0-9]{64})$/D', $token, $m)) {
        return 'missing_or_invalid';
    }
    $expected = hash_hmac('sha256', $scope . '|' . $m[1] . '.' . $m[2], wp_salt('nonce'));
    if (!hash_equals($expected, $m[3]) || (int)$m[1] > $now + 60 || $now - (int)$m[1] > 86400) {
        return 'missing_or_invalid';
    }
    return $now - (int)$m[1] < 2 ? 'fast' : 'valid';
}

function emdo_rg_fields($scope) {
    // No JS, no external assets, no mandatory extra interaction.
    echo '<input type="hidden" name="emdo_rg_token" value="' . esc_attr(emdo_rg_token($scope)) . '">';
    echo '<div aria-hidden="true" hidden style="display:none!important"><label for="emdo_rg_ref_' . esc_attr($scope) . '">Referencia (dejar vacío)</label><input id="emdo_rg_ref_' . esc_attr($scope) . '" type="text" name="emdo_rg_reference" value="" tabindex="-1" autocomplete="off"></div>';
}

function emdo_rg_record($key) {
    // Only aggregate counts, no emails, usernames, IPs, tokens or passwords.
    $today = gmdate('Y-m-d');
    $days = get_option('emdo_rg_daily_v1', array());
    if (!is_array($days)) { $days = array(); }
    $cutoff = gmdate('Y-m-d', time() - 13 * DAY_IN_SECONDS);
    foreach ($days as $day => $row) {
        if ($day < $cutoff) { unset($days[$day]); }
    }
    if (!isset($days[$today]) || !is_array($days[$today])) { $days[$today] = array(); }
    $days[$today][$key] = 1 + (int)($days[$today][$key] ?? 0);
    update_option('emdo_rg_daily_v1', $days, false);
}

function emdo_rg_bad_token_attempts($ip, $now = null) {
    // Do not trust user-controlled forwarding headers. Ignore private/reserved
    // addresses (e.g. a local reverse proxy), to avoid a site-wide rate limit.
    if (!is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return 0;
    }
    $now = (int)($now ?? time());
    $window = (int)floor($now / 900);
    $key = 'emdo_rg_' . substr(hash_hmac('sha256', $ip . '|' . $window, wp_salt('auth')), 0, 40);
    $count = min(1000, 1 + (int)get_transient($key));
    set_transient($key, $count, 900);
    return $count;
}

function emdo_rg_decision($state, $trap, $bad_count) {
    // A fast form is not sufficient evidence. Missing/stale tokens by themselves
    // are not blocked: old cached pages and alternative clients remain usable.
    if (($state === 'valid' || $state === 'fast') && $trap) { return 'honeypot'; }
    if ($state === 'missing_or_invalid' && $bad_count > 30) { return 'rate'; }
    return 'allow';
}

function emdo_rg_validate($errors, $scope) {
    if (!($errors instanceof WP_Error) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { return $errors; }
    $GLOBALS['emdo_rg_registration_scope'] = $scope;
    $raw = $_POST['emdo_rg_token'] ?? '';
    $token = is_string($raw) ? wp_unslash($raw) : '';
    $state = emdo_rg_token_state($scope, $token);
    $raw_trap = $_POST['emdo_rg_reference'] ?? '';
    $trap = !is_string($raw_trap) || trim(wp_unslash($raw_trap)) !== '';
    $count = $state === 'missing_or_invalid' ? emdo_rg_bad_token_attempts($_SERVER['REMOTE_ADDR'] ?? '') : 0;
    $decision = emdo_rg_decision($state, $trap, $count);
    emdo_rg_record($scope . '_attempt');
    if ($state !== 'valid') { emdo_rg_record($scope . '_' . $state); }
    if ($decision !== 'allow') {
        emdo_rg_record($scope . '_blocked_' . $decision);
        // Localized and recoverable; no CAPTCHA or account deletion.
        $errors->add('emdo_registration_guard', __('No hemos podido validar el registro. Recarga la página y vuelve a intentarlo en unos minutos.', 'emdo-registration-guard'));
    }
    return $errors;
}

// Scope: the classic WooCommerce standalone registration handler only.
// Never hook woocommerce_registration_errors (also used by checkout).
add_action('woocommerce_register_form', static function() { emdo_rg_fields('woo'); }, 20);
add_filter('woocommerce_process_registration_errors', static function($errors) {
    if (isset($_POST['register']) && !isset($_POST['woocommerce-process-checkout-nonce']) &&
        !isset($_POST['woocommerce_checkout_place_order']) && !(defined('WC_DOING_AJAX') && WC_DOING_AJAX)) {
        return emdo_rg_validate($errors, 'woo');
    }
    return $errors;
}, 20, 1);

// Native WordPress registration only. No login, checkout, REST, vendor or
// administrative registration filter changes.
add_action('register_form', static function() { emdo_rg_fields('native'); }, 20);
add_filter('registration_errors', static function($errors) {
    if (($GLOBALS['pagenow'] ?? '') === 'wp-login.php' &&
        isset($_REQUEST['action']) && $_REQUEST['action'] === 'register') {
        return emdo_rg_validate($errors, 'native');
    }
    return $errors;
}, 20, 1);

// Observe successful registrations through other routes too, without blocking.
add_action('user_register', static function() {
    $scope = $GLOBALS['emdo_rg_registration_scope'] ?? 'other';
    if (!in_array($scope, array('woo', 'native'), true)) { $scope = 'other'; }
    emdo_rg_record($scope . '_created');
}, 20, 0);

add_action('wp_dashboard_setup', static function() {
    if (!current_user_can('manage_options')) { return; }
    wp_add_dashboard_widget('emdo_rg_stats', 'EMDO: protección de registros', static function() {
        $days = get_option('emdo_rg_daily_v1', array());
        if (!is_array($days)) { $days = array(); }
        krsort($days);
        echo '<p>Altas públicas, bloqueos y otras altas. Datos agregados de los últimos 14 días. Las otras altas pueden incluir compras, vendedores o administradores.</p>';
        echo '<table class="widefat striped"><thead><tr><th>Fecha (UTC)</th><th>Intentos</th><th>Bloqueados</th><th>Altas públicas</th><th>Otras altas</th></tr></thead><tbody>';
        foreach (array_slice($days, 0, 14, true) as $day => $row) {
            if ($day < gmdate('Y-m-d', time() - 13 * DAY_IN_SECONDS)) { continue; }
            $attempts = (int)($row['woo_attempt'] ?? 0) + (int)($row['native_attempt'] ?? 0);
            $blocked = (int)($row['woo_blocked_honeypot'] ?? 0) + (int)($row['native_blocked_honeypot'] ?? 0) +
                (int)($row['woo_blocked_rate'] ?? 0) + (int)($row['native_blocked_rate'] ?? 0);
            $created = (int)($row['woo_created'] ?? 0) + (int)($row['native_created'] ?? 0);
            echo '<tr><td>' . esc_html($day) . '</td><td>' . $attempts . '</td><td>' . $blocked . '</td><td>' . $created . '</td><td>' . (int)($row['other_created'] ?? 0) . '</td></tr>';
        }
        echo '</tbody></table>';
    });
});
