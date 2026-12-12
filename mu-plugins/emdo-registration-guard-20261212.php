<?php
/**
 * Plugin Name: EMDO - Protección local de altas
 * Description: Protección conservadora del registro público y métricas agregadas sin servicios externos.
 * Version: 1.1.0
 */
if (!defined('ABSPATH')) { exit; }

define('EMDO_REG_GUARD_VERSION', '1.1.0');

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
    // Require a genuine signed standalone registration form. Fast humans
    // remain allowed. Checkout and integration APIs never use this gate.
    if ($trap) { return 'honeypot'; }
    if ($state === 'missing_or_invalid') { return $bad_count > 30 ? 'rate' : 'token'; }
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
// This hook is specific to WC_Form_Handler::process_registration.
// Do not trust caller-supplied checkout fields as a reason to bypass it.
add_filter('woocommerce_process_registration_errors', static function($errors) {
    return emdo_rg_validate($errors, 'woo');
}, 20, 1);

// Close only the native wp-login.php registration action identified in the
// audit. Do not change users_can_register globally: marketplace extensions
// may depend on it. Login, password reset and authenticated API are unchanged.
function emdo_rg_native_target() {
    return function_exists('wc_get_page_permalink') ? wc_get_page_permalink('myaccount') : home_url('/mi-cuenta/');
}
add_action('login_form_register', static function() {
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    if ($post) {
        emdo_rg_record('native_attempt');
        emdo_rg_record('native_blocked_closed');
    }
    nocache_headers();
    wp_safe_redirect(emdo_rg_native_target(), $post ? 303 : 302);
    exit;
}, 0);
add_filter('register_url', static function($url) {
    return emdo_rg_native_target();
}, 20);
add_filter('registration_errors', static function($errors) {
    if ($errors instanceof WP_Error && ($GLOBALS['pagenow'] ?? '') === 'wp-login.php') {
        $errors->add('emdo_native_registration_closed', __('Utiliza Mi cuenta para registrarte.', 'emdo-registration-guard'));
    }
    return $errors;
}, 20, 1);

// WooCommerce normally excludes its account page from caches. Also emit
// no-cache headers for this page explicitly to avoid serving expired forms.
add_action('template_redirect', static function() {
    if (function_exists('is_account_page') && is_account_page() && !is_user_logged_in()) {
        nocache_headers();
    }
}, 0);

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
                (int)($row['woo_blocked_rate'] ?? 0) + (int)($row['native_blocked_rate'] ?? 0) +
                (int)($row['woo_blocked_token'] ?? 0) + (int)($row['native_blocked_closed'] ?? 0);
            $created = (int)($row['woo_created'] ?? 0) + (int)($row['native_created'] ?? 0);
            echo '<tr><td>' . esc_html($day) . '</td><td>' . $attempts . '</td><td>' . $blocked . '</td><td>' . $created . '</td><td>' . (int)($row['other_created'] ?? 0) . '</td></tr>';
        }
        echo '</tbody></table>';
    });
});
