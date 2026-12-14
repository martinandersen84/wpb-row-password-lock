<?php
/**
 * Plugin Name: WPBakery Row Password Lock
 * Description: Protect WPBakery rows by password or user roles. Features: multiple passwords, insensitive mode, session duration, custom HTML title/text, styling classes, alignment.
 * Author: Martin Andersen
 * Author URI: https://martinandersen.es
 * Version: 0.6.17
 * Requires at least: 5.6
 * Requires PHP: 7.2
 * Text Domain: ideaa-row-lock
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) { exit; }

// Auto-update from GitHub
require_once __DIR__ . '/vendor/plugin-update-checker/plugin-update-checker.php';
use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

PucFactory::buildUpdateChecker(
    'https://github.com/martinandersen84/wpb-row-password-lock/',
    __FILE__,
    'wpb-row-password-lock'
);

if (!class_exists('IDEAA_WPB_Row_Password_Lock_Simple')) :

class IDEAA_WPB_Row_Password_Lock_Simple {
  const COOKIE_PREFIX = 'ideaa_row_unlock_';

  /**
   * Cloudflare's published ranges (https://www.cloudflare.com/ips/, December 2026).
   * CF-Connecting-IP is only trusted when REMOTE_ADDR is one of them.
   * Filterable with 'ideaa_row_lock_cloudflare_ranges'.
   */
  const CLOUDFLARE_RANGES = [
    '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
    '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
    '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
    '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
    '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
    '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
  ];

  public function __construct() {
    add_action('plugins_loaded',       [$this, 'load_textdomain']);
    add_action('vc_after_init',        [$this, 'add_vc_params']);
    add_action('wp_head',              [$this, 'inline_css']);
    add_action('template_redirect',    [$this, 'handle_lock_reset']);
    add_action('template_redirect',    [$this, 'handle_unlock_post']);
    add_action('template_redirect',    [$this, 'maybe_disable_cache']);
    add_filter('pre_do_shortcode_tag', [$this, 'maybe_lock_row_pre'], 10, 4);
    add_filter('do_shortcode_tag',     [$this, 'maybe_lock_row_post'], 10, 4);
  }

  public function load_textdomain() {
    load_plugin_textdomain('ideaa-row-lock', false, dirname(plugin_basename(__FILE__)) . '/languages');
  }

  public function add_vc_params() {
    if (!function_exists('vc_add_param')) { return; }

    $roles = function_exists('wp_roles') ? wp_roles()->get_names() : [];
    $role_opts = [];
    foreach ($roles as $key => $label) { $role_opts[$label] = $key; }
    $role_opts[__('Guest', 'ideaa-row-lock')] = 'guest';

    $group = __('Protection', 'ideaa-row-lock');

    // Dependencies - WPBakery cascades these: if Mode is hidden, its dependents hide too
    $dep_enable   = ['element' => 'ideaa_lock_enable', 'value' => 'yes'];
    $dep_password = ['element' => 'ideaa_lock_mode', 'value' => 'password'];  // Mode only shows when Enable=yes
    $dep_roles    = ['element' => 'ideaa_lock_mode', 'value' => 'roles'];     // Mode only shows when Enable=yes

    $fields = [
      [
        'type'       => 'checkbox',
        'heading'    => __('Enable lock', 'ideaa-row-lock'),
        'param_name' => 'ideaa_lock_enable',
        'value'      => [__('Yes', 'ideaa-row-lock') => 'yes'],
        'group'      => $group,
      ],
      [
        'type'        => 'dropdown',
        'heading'     => __('Lock mode', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_mode',
        'value'       => [
          __('Password', 'ideaa-row-lock')   => 'password',
          __('User roles', 'ideaa-row-lock') => 'roles',
        ],
        'std'         => 'password',
        'group'       => $group,
        'dependency'  => $dep_enable,
        'description' => __('In Password mode, you can append ?lock_reset=1 to the URL to reset the lock cookie for testing.', 'ideaa-row-lock'),
      ],

      // ========== Password mode fields ==========
      [
        'type'        => 'textfield',
        'heading'     => __('Passwords (comma-separated)', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_password',
        'group'       => $group,
        'dependency'  => $dep_password,
        'description' => __('Enter one or more passwords, separated by commas.', 'ideaa-row-lock'),
      ],
      [
        'type'        => 'checkbox',
        'heading'     => __('Ignore case and accents', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_insensitive',
        'value'       => [__('Yes', 'ideaa-row-lock') => 'yes'],
        'group'       => $group,
        'dependency'  => $dep_password,
        'description' => __('Treat "Café" and "cafe" as the same password.', 'ideaa-row-lock'),
      ],
      [
        'type'        => 'textfield',
        'heading'     => __('Session duration (minutes)', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_duration',
        'group'       => $group,
        'dependency'  => $dep_password,
        'description' => __('How long the unlocked session lasts. Default 43200 (30 days). Range: 5-43200.', 'ideaa-row-lock'),
      ],
      [
        'type'        => 'checkbox',
        'heading'     => __('Hide password characters', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_hide_password',
        'value'       => [__('Yes', 'ideaa-row-lock') => 'yes'],
        'std'         => 'yes',
        'group'       => $group,
        'dependency'  => $dep_password,
        'description' => __('If enabled, the password field uses hidden characters.', 'ideaa-row-lock'),
      ],
      [
        'type'        => 'checkbox',
        'heading'     => __('Show "reveal password" toggle', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_show_toggle',
        'value'       => [__('Yes', 'ideaa-row-lock') => 'yes'],
        'group'       => $group,
        'dependency'  => [
          'element' => 'ideaa_lock_hide_password',
          'value'   => 'yes',
        ],
      ],
      [
        'type'        => 'textfield',
        'heading'     => __('Error message', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_error_msg',
        'group'       => $group,
        'dependency'  => $dep_password,
        'description' => __('Message shown when password is incorrect. Leave empty for default.', 'ideaa-row-lock'),
      ],

      // ========== Roles mode fields ==========
      [
        'type'        => 'checkbox',
        'heading'     => __('Allowed roles', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_roles',
        'value'       => $role_opts,
        'group'       => $group,
        'dependency'  => $dep_roles,
        'description' => __('Users with these roles (or Guest) will be allowed to view the content.', 'ideaa-row-lock'),
      ],
      [
        'type'        => 'checkbox',
        'heading'     => __('Invert selection (block selected roles)', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_roles_invert',
        'value'       => [__('Yes', 'ideaa-row-lock') => 'yes'],
        'group'       => $group,
        'dependency'  => $dep_roles,
      ],
      [
        'type'        => 'dropdown',
        'heading'     => __('When blocked', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_roles_behavior',
        'value'       => [
          __('Show message', 'ideaa-row-lock') => 'show',
          __('Hide element', 'ideaa-row-lock') => 'hide',
        ],
        'std'         => 'show',
        'group'       => $group,
        'dependency'  => $dep_roles,
        'description' => __('Choose whether to show the message or hide the element for unauthorized users.', 'ideaa-row-lock'),
      ],

      // ========== Common display fields ==========
      [
        'type'        => 'dropdown',
        'heading'     => __('Title heading level', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_title_level',
        'value'       => ['H1'=>'h1','H2'=>'h2','H3'=>'h3','H4'=>'h4','H5'=>'h5','H6'=>'h6'],
        'std'         => 'h3',
        'group'       => $group,
        'dependency'  => $dep_enable,
      ],
      [
        'type'        => 'textfield',
        'heading'     => __('Title', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_title',
        'group'       => $group,
        'dependency'  => $dep_enable,
        'description' => __('Custom title text. Leave empty for default.', 'ideaa-row-lock'),
      ],
      [
        'type'        => 'textarea_raw_html',
        'heading'     => __('Text HTML', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_text_html',
        'group'       => $group,
        'dependency'  => $dep_enable,
        'description' => __('Custom HTML for the text below the title. Leave empty for default.', 'ideaa-row-lock'),
      ],
      [
        'type'        => 'dropdown',
        'heading'     => __('Form alignment', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_align',
        'value'       => [__('Left','ideaa-row-lock')=>'left', __('Center','ideaa-row-lock')=>'center', __('Right','ideaa-row-lock')=>'right'],
        'std'         => 'left',
        'group'       => $group,
        'dependency'  => $dep_enable,
      ],
      [
        'type'        => 'textfield',
        'heading'     => __('Background color', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_bg_color',
        'group'       => $group,
        'dependency'  => $dep_enable,
        'description' => __('Optional. Enter any CSS color value. Leave empty to inherit the row/page background.', 'ideaa-row-lock'),
      ],
      [
        'type'        => 'textfield',
        'heading'     => __('Title CSS class', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_title_class',
        'group'       => $group,
        'dependency'  => $dep_enable,
      ],
      [
        'type'        => 'textfield',
        'heading'     => __('Text CSS class', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_text_class',
        'group'       => $group,
        'dependency'  => $dep_enable,
      ],
      [
        'type'        => 'textfield',
        'heading'     => __('Input CSS class', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_input_class',
        'group'       => $group,
        'dependency'  => $dep_password,
      ],
      [
        'type'        => 'textfield',
        'heading'     => __('Button CSS class', 'ideaa-row-lock'),
        'param_name'  => 'ideaa_lock_button_class',
        'group'       => $group,
        'dependency'  => $dep_password,
      ],
    ];

    foreach (['vc_row', 'vc_row_inner'] as $sc) {
      foreach ($fields as $f) { vc_add_param($sc, $f); }
    }
  }

  private function is_row_tag($tag) {
    $tags = apply_filters('ideaa_row_lock_tags', ['vc_row','vc_row_inner','uncode_vc_row','uncode_vc_row_inner']);
    return in_array($tag, $tags, true);
  }

  private function parse_passwords($raw) {
    $out = [];
    foreach (explode(',', (string)$raw) as $p) { $p = trim($p); if ($p !== '') $out[] = $p; }
    return $out;
  }

  private function normalize_for_compare($s) {
    $s = trim((string)$s);
    if ($s === '') return $s;
    $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
    if (class_exists('Normalizer')) {
      $s = Normalizer::normalize($s, Normalizer::FORM_D);
      $s = preg_replace('/\p{Mn}+/u', '', $s);
    } else {
      $tmp = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
      if ($tmp !== false) $s = $tmp;
    }
    $s = preg_replace('/\s+/u', ' ', $s);
    return trim($s);
  }

  private function derive_lock_id($post_id, $attr) {
    // The lock id is printed in the public form. A plain md5 of the seed let
    // anyone test password guesses offline against it, skipping the rate
    // limit; keying it with the site's salt closes that. Changing it once
    // (0.6.16) asks visitors who had unlocked a row for the password again.
    $seed = $post_id . '|' . ($attr['ideaa_lock_password'] ?? '') . '|' . ($attr['el_id'] ?? '');
    return substr(hash_hmac('sha256', $seed, wp_salt('auth')), 0, 12);
  }

  private function parse_roles($attr) {
    $raw = (string)($attr['ideaa_lock_roles'] ?? '');
    if ($raw === '') return [];
    $out = [];
    foreach (explode(',', $raw) as $p) { $p = trim($p); if ($p !== '') $out[] = $p; }
    return $out;
  }

  private function user_has_access($attr) {
    $roles_sel = $this->parse_roles($attr);
    $invert = (($attr['ideaa_lock_roles_invert'] ?? '') === 'yes');

    if (!is_user_logged_in()) {
      $has = in_array('guest', $roles_sel, true);
      return $invert ? !$has : $has;
    }
    $user = wp_get_current_user();
    $has_role = false;
    foreach ((array)$user->roles as $r) { if (in_array($r, $roles_sel, true)) { $has_role = true; break; } }
    return $invert ? !$has_role : $has_role;
  }

  /**
   * Client IP for the attempt limit: REMOTE_ADDR, or CF-Connecting-IP only when
   * REMOTE_ADDR is a Cloudflare address (any client can send that header, so it
   * is ignored otherwise). If the web server already rewrote REMOTE_ADDR to the
   * client IP (e.g. LiteSpeed), that value is used as is. X-Forwarded-For is
   * never used.
   */
  private function client_ip() {
    $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if (filter_var($remote, FILTER_VALIDATE_IP) === false) return '0.0.0.0';

    $cf_ip = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    if ($cf_ip !== '' && filter_var($cf_ip, FILTER_VALIDATE_IP) !== false) {
      $ranges = (array) apply_filters('ideaa_row_lock_cloudflare_ranges', self::CLOUDFLARE_RANGES);
      foreach ($ranges as $cidr) {
        if ($this->ip_in_cidr($remote, (string)$cidr)) return $cf_ip;
      }
    }
    return $remote;
  }

  /**
   * IPv4/IPv6 CIDR match ("1.2.3.0/24", "2400:cb00::/32"; no prefix = exact IP).
   * IPv4-mapped IPv6 addresses (::ffff:1.2.3.4) are compared as IPv4.
   */
  private function ip_in_cidr($ip, $cidr) {
    $parts  = explode('/', trim($cidr), 2);
    $ip_bin  = @inet_pton($ip);
    $net_bin = @inet_pton($parts[0]);
    if ($ip_bin === false || $net_bin === false) return false;

    $mapped = str_repeat("\0", 10) . "\xff\xff";
    if (strlen($ip_bin) === 16 && strncmp($ip_bin, $mapped, 12) === 0) $ip_bin = substr($ip_bin, 12);
    if (strlen($ip_bin) !== strlen($net_bin)) return false;

    $max  = strlen($net_bin) * 8;
    $bits = (isset($parts[1]) && $parts[1] !== '') ? $parts[1] : (string)$max;
    if (!preg_match('/^\d{1,3}$/', $bits) || (int)$bits > $max) return false;
    $bits = (int)$bits;

    $bytes = intdiv($bits, 8);
    if ($bytes > 0 && substr($ip_bin, 0, $bytes) !== substr($net_bin, 0, $bytes)) return false;
    $rest = $bits % 8;
    if ($rest > 0) {
      $mask = (0xFF << (8 - $rest)) & 0xFF;
      if ((ord($ip_bin[$bytes]) & $mask) !== (ord($net_bin[$bytes]) & $mask)) return false;
    }
    return true;
  }

  private function rate_limit_key($post_id, $lock_id) {
    return 'ideaa_rl_'.$post_id.'_'.$lock_id.'_'.md5($this->client_ip());
  }
  private function check_rate_limit($post_id, $lock_id) {
    $val = get_transient($this->rate_limit_key($post_id, $lock_id));
    return $val ? intval($val) : 0;
  }
  private function bump_rate_limit($post_id, $lock_id) {
    $k = $this->rate_limit_key($post_id, $lock_id);
    $val = intval(get_transient($k)); $val++;
    set_transient($k, $val, 10 * MINUTE_IN_SECONDS);
    return $val;
  }
  private function reset_rate_limit($post_id, $lock_id) { delete_transient($this->rate_limit_key($post_id, $lock_id)); }

  /**
   * Key of the unlock token (cookie name and transient). A derived lock id
   * already changes with the passwords; an explicit ideaa_lock_id does not, so
   * a short keyed hash of the row's passwords is appended: changing them
   * invalidates the sessions already unlocked.
   */
  private function token_key($post_id, $lock_id, $attr) {
    $key = $post_id . '_' . $lock_id;
    if (trim((string)($attr['ideaa_lock_id'] ?? '')) !== '') {
      $passwords = implode("\n", $this->parse_passwords($attr['ideaa_lock_password'] ?? ''));
      $key .= '_' . substr(wp_hash('ideaa_row_lock|' . $passwords), 0, 10);
    }
    return $key;
  }
  private function mk_token_name($post_id, $lock_id, $attr) { return self::COOKIE_PREFIX . $this->token_key($post_id, $lock_id, $attr); }
  private function token_transient($post_id, $lock_id, $attr, $token) { return 'ideaa_tok_' . $this->token_key($post_id, $lock_id, $attr) . '_' . $token; }
  private function store_token($post_id, $lock_id, $attr, $token, $ttl) { set_transient($this->token_transient($post_id, $lock_id, $attr, $token), 1, $ttl); }
  private function has_token($post_id, $lock_id, $attr, $token) { return (bool) get_transient($this->token_transient($post_id, $lock_id, $attr, $token)); }

  private function get_duration_ttl($attr) {
    $m = intval($attr['ideaa_lock_duration'] ?? 43200);
    if ($m < 5) $m = 5; if ($m > 43200) $m = 43200;
    return $m * 60;
  }

  /**
   * Decode WPBakery textarea_raw_html content.
   * textarea_raw_html stores content as base64(rawurlencode(content)).
   */
  private function decode_textarea_html($val) {
    $val = trim((string)$val);
    if ($val === '') return '';
    
    // textarea_raw_html stores content as base64(rawurlencode(content))
    $decoded = base64_decode($val, true);
    if ($decoded !== false) {
      return rawurldecode($decoded);
    }
    
    // Fallback: return as-is for backwards compatibility
    return $val;
  }

  /**
   * Handle ?lock_reset=1 — runs at template_redirect (before any output),
   * so setcookie() works correctly.
   */
  public function handle_lock_reset() {
    if (($_GET['lock_reset'] ?? '') !== '1') return;
    if (!is_singular()) return;

    $post = get_queried_object();
    if (!$post || !isset($post->post_content)) return;
    $post_id = $post->ID;

    $tags = apply_filters('ideaa_row_lock_tags', ['vc_row','vc_row_inner','uncode_vc_row','uncode_vc_row_inner']);
    foreach ($tags as $tag) {
      if (!preg_match_all('/\[' . preg_quote($tag, '/') . '([^\]]*)\]/', $post->post_content, $matches, PREG_SET_ORDER)) continue;
      foreach ($matches as $match) {
        $attrs = shortcode_parse_atts($match[1]);
        if (!is_array($attrs)) continue;
        if (($attrs['ideaa_lock_enable'] ?? '') !== 'yes') continue;
        if (($attrs['ideaa_lock_mode'] ?? 'password') !== 'password') continue;

        $lock_id = trim((string)($attrs['ideaa_lock_id'] ?? ''));
        if ($lock_id === '') $lock_id = $this->derive_lock_id($post_id, $attrs);

        $name = $this->mk_token_name($post_id, $lock_id, $attrs);
        $old_token = sanitize_text_field($_COOKIE[$name] ?? '');
        if ($old_token !== '') {
          delete_transient($this->token_transient($post_id, $lock_id, $attrs, $old_token));
        }
        $cookie_args = ['expires' => time() - 3600, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax'];
        if (PHP_VERSION_ID >= 70300) {
          setcookie($name, '', $cookie_args);
        } else {
          setcookie($name, '', time() - 3600, '/; SameSite=Lax', '', is_ssl(), true);
        }
        unset($_COOKIE[$name]);
      }
    }

    wp_safe_redirect(esc_url_raw(remove_query_arg('lock_reset'))); exit;
  }

  public function handle_unlock_post() {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || empty($_POST['ideaa_row_key']) || empty($_POST['_wpnonce'])) return;

    $key = sanitize_text_field(wp_unslash($_POST['ideaa_row_key']));
    if (strpos($key, ':') === false) return;
    [$post_id, $lock_id] = array_map('sanitize_text_field', explode(':', $key, 2));
    $post_id = intval($post_id);

    if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'ideaa_unlock_' . $key)) return;
    if ($this->check_rate_limit($post_id, $lock_id) >= 5) wp_die(__('Too many attempts. Please try again later.', 'ideaa-row-lock'), 429);

    $entered_raw = trim((string)wp_unslash($_POST['ideaa_row_password'] ?? ''));
    if ($entered_raw === '') { $this->bump_rate_limit($post_id, $lock_id); return; }

    $post = get_post($post_id);
    if (!$post) return;
    $content = $post->post_content;

    $attrs_found = null;
    $tags = apply_filters('ideaa_row_lock_tags', ['vc_row','vc_row_inner','uncode_vc_row','uncode_vc_row_inner']);
    foreach ($tags as $tag) {
      if (preg_match_all('/\[' . preg_quote($tag, '/') . '([^\]]*)\]/', $content, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $match) {
          $attrs = shortcode_parse_atts($match[1]);
          if (!is_array($attrs)) {
            $attrs = [];
          }
          if (($attrs['ideaa_lock_enable'] ?? '') === 'yes' && (($attrs['ideaa_lock_mode'] ?? 'password') === 'password')) {
            $cur_id = trim((string)($attrs['ideaa_lock_id'] ?? ''));
            if ($cur_id === '') $cur_id = $this->derive_lock_id($post_id, $attrs);
            if ($cur_id === $lock_id) { $attrs_found = $attrs; break 2; }
          }
        }
      }
    }

    if ($attrs_found === null) {
      $this->bump_rate_limit($post_id, $lock_id);
      wp_safe_redirect(esc_url_raw(add_query_arg('ideaa_err', '1', remove_query_arg(['relock','lock_reset','ideaa_err'])))); exit;
    }

    $passwords = $this->parse_passwords($attrs_found['ideaa_lock_password'] ?? '');
    if (empty($passwords)) { wp_safe_redirect(esc_url_raw(remove_query_arg(['relock','lock_reset','ideaa_err']))); exit; }

    $insensitive = (($attrs_found['ideaa_lock_insensitive'] ?? '') === 'yes');
    $ok = false;
    if ($insensitive) {
      $entered = $this->normalize_for_compare($entered_raw);
      foreach ($passwords as $p) { if ($this->normalize_for_compare($p) === $entered) { $ok = true; break; } }
    } else {
      foreach ($passwords as $p) { if (hash_equals($p, $entered_raw)) { $ok = true; break; } }
    }

    if (!$ok) {
      $this->bump_rate_limit($post_id, $lock_id);
      wp_safe_redirect(esc_url_raw(add_query_arg('ideaa_err', '1', remove_query_arg(['relock','lock_reset','ideaa_err'])))); exit;
    }

    $this->reset_rate_limit($post_id, $lock_id);
    $ttl   = $this->get_duration_ttl($attrs_found);
    $token = wp_generate_password(32, false, false);
    $name  = $this->mk_token_name($post_id, $lock_id, $attrs_found);
    $this->store_token($post_id, $lock_id, $attrs_found, $token, $ttl);
    $cookie_args = ['expires' => time() + $ttl, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax'];
    if (PHP_VERSION_ID >= 70300) {
      setcookie($name, $token, $cookie_args);
    } else {
      setcookie($name, $token, time() + $ttl, '/; SameSite=Lax', '', is_ssl(), true);
    }

    wp_safe_redirect(esc_url_raw(remove_query_arg(['relock','lock_reset','ideaa_err']))); exit;
  }

  private function get_title_and_text($attr, $mode) {
    $level   = $attr['ideaa_lock_title_level'] ?? 'h3';
    $heading = in_array($level, ['h1','h2','h3','h4','h5','h6'], true) ? $level : 'h3';

    // Title is plain text (ideaa_lock_title), text is HTML (ideaa_lock_text_html as base64)
    $raw_title = trim((string)($attr['ideaa_lock_title'] ?? ''));
    $raw_text  = $this->decode_textarea_html($attr['ideaa_lock_text_html'] ?? '');

    $title = ($raw_title === '') ? (($mode === 'roles') ? __('Content restricted', 'ideaa-row-lock') : __('Content locked', 'ideaa-row-lock')) : $raw_title;
    $text_html = (trim($raw_text) === '') ? (($mode === 'roles') ? __('You are not authorized to view the content of this section.', 'ideaa-row-lock') : __('Enter the password to view the content of this section.', 'ideaa-row-lock')) : $raw_text;

    return [$heading, $title, $text_html];
  }

  private function lock_form_html($post_id, $lock_id, $attr, $mode) {
    $key      = $post_id . ':' . $lock_id;
    $align    = $attr['ideaa_lock_align'] ?? 'left';
    $title_cl = $attr['ideaa_lock_title_class'] ?? '';
    $text_cl  = $attr['ideaa_lock_text_class'] ?? '';
    $input_cl = $attr['ideaa_lock_input_class'] ?? '';
    $btn_cl   = $attr['ideaa_lock_button_class'] ?? '';
    $show_tgl = (($attr['ideaa_lock_show_toggle'] ?? '') === 'yes');
    $hide_pwd = (($attr['ideaa_lock_hide_password'] ?? 'yes') !== '');
    $bg_color = trim((string)($attr['ideaa_lock_bg_color'] ?? ''));

    [$heading, $title, $text_html] = $this->get_title_and_text($attr, $mode);

    // Title is plain text, escape it
    $title_safe = esc_html($title);
    // Text is HTML, sanitize it
    $text_safe  = wp_kses_post($text_html);

    // Error message (custom or default)
    $error_msg = trim((string)($attr['ideaa_lock_error_msg'] ?? ''));
    if ($error_msg === '') {
      $error_msg = __('The password is incorrect or you exceeded the attempts.', 'ideaa-row-lock');
    }

    $align_style = ($align === 'center') ? 'text-align:center;' : (($align === 'right') ? 'text-align:right;' : 'text-align:left;');
    if ($bg_color !== '') {
      $align_style .= 'background:' . esc_attr($bg_color) . ';';
    }
    $input_wrap_style = ($align === 'center') ? 'justify-content:center;' : (($align === 'right') ? 'justify-content:flex-end;' : 'justify-content:flex-start;');

    // Sanitize heading tag
    $heading_tag = in_array($heading, ['h1','h2','h3','h4','h5','h6'], true) ? $heading : 'h3';

    ob_start(); ?>
    <div class="ideaa-row-lock" style="<?php echo esc_attr($align_style); ?>">
      <form method="<?php echo ($mode === 'password') ? 'post' : 'get'; ?>" class="ideaa-row-lock-form">
        <<?php echo $heading_tag; ?> class="ideaa-row-lock-title <?php echo esc_attr($title_cl); ?>"><?php echo $title_safe; ?></<?php echo $heading_tag; ?>>
        <div class="ideaa-row-lock-text <?php echo esc_attr($text_cl); ?>"><?php echo $text_safe; ?></div>

        <?php if ($mode === 'password') : ?>
          <?php if (!empty($_GET['ideaa_err']) && $_GET['ideaa_err'] == '1') : ?>
            <p class="ideaa-row-lock-error"><?php echo esc_html($error_msg); ?></p>
          <?php endif; ?>

          <div class="ideaa-row-lock-input-wrap" style="<?php echo esc_attr($input_wrap_style); ?>">
            <input type="<?php echo $hide_pwd ? 'password' : 'text'; ?>" name="ideaa_row_password" class="ideaa-row-lock-input <?php echo esc_attr($input_cl); ?>" placeholder="<?php echo esc_attr__('Password', 'ideaa-row-lock'); ?>" required />
            <?php if ($hide_pwd && $show_tgl): ?>
              <label class="ideaa-row-lock-toggle">
                <input type="checkbox" class="ideaa-row-lock-checkbox" onclick="(function(cb){try{var i=cb.closest('.ideaa-row-lock').querySelector('.ideaa-row-lock-input'); if(i){i.type = cb.checked ? 'text' : 'password';}}catch(e){}})(this)"> <?php echo esc_html__('Show', 'ideaa-row-lock'); ?>
              </label>
            <?php endif; ?>
          </div>

          <input type="hidden" name="ideaa_row_key" value="<?php echo esc_attr($key); ?>" />
          <?php wp_nonce_field('ideaa_unlock_' . $key); ?>

          <div class="ideaa-row-lock-button-row" style="<?php echo esc_attr($input_wrap_style); ?>">
            <button type="submit" name="ideaa_row_unlock" value="1" class="ideaa-row-lock-button <?php echo esc_attr($btn_cl); ?>">
              <?php echo esc_html__('Unlock', 'ideaa-row-lock'); ?>
            </button>
          </div>
        <?php endif; ?>
      </form>
    </div>
    <?php
    return ob_get_clean();
  }

  private function is_unlocked($post_id, $lock_id, $attr) {
    $name = $this->mk_token_name($post_id, $lock_id, $attr);
    $tok = sanitize_text_field($_COOKIE[$name] ?? '');
    return ($tok !== '') && $this->has_token($post_id, $lock_id, $attr, $tok);
  }

  /**
   * Prevent caching for pages with locked content (password or roles).
   * Integrates with LiteSpeed Cache, WP Super Cache, W3TC, and sends
   * standard Cache-Control headers so Cloudflare and proxies don't cache.
   * Called at template_redirect (before any output) for the queried post, and
   * again while rendering a locked row as a fallback for rows shown elsewhere.
   */
  private function set_no_cache_headers() {
    static $done = false;
    if ($done) return;
    $done = true;

    // LiteSpeed Cache
    do_action('litespeed_control_set_nocache', 'ideaa-row-lock: password-protected content');
    do_action('litespeed_tag_add', 'ideaa_row_lock');

    // WP Super Cache
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);

    // W3 Total Cache
    if (!defined('DONOTCACHEOBJECT')) define('DONOTCACHEOBJECT', true);

    // Standard HTTP headers (also tells Cloudflare not to cache)
    if (!headers_sent()) {
      nocache_headers(); // Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private
      header('Pragma: no-cache');
    }
  }

  /**
   * template_redirect: if the queried post has a row with the lock enabled,
   * disable caching before anything is printed.
   */
  public function maybe_disable_cache() {
    if (!is_singular()) return;
    $post = get_queried_object();
    if (!$post || !isset($post->post_content)) return;
    if ($this->content_has_lock($post->post_content)) $this->set_no_cache_headers();
  }

  private function content_has_lock($content) {
    $content = (string)$content;
    if (strpos($content, 'ideaa_lock_enable') === false) return false;

    $tags = apply_filters('ideaa_row_lock_tags', ['vc_row','vc_row_inner','uncode_vc_row','uncode_vc_row_inner']);
    foreach ($tags as $tag) {
      if (!preg_match_all('/\[' . preg_quote($tag, '/') . '([^\]]*)\]/', $content, $matches, PREG_SET_ORDER)) continue;
      foreach ($matches as $match) {
        $attrs = shortcode_parse_atts($match[1]);
        if (is_array($attrs) && ($attrs['ideaa_lock_enable'] ?? '') === 'yes') return true;
      }
    }
    return false;
  }

  private function maybe_block_row($attr) {
    if (($attr['ideaa_lock_enable'] ?? '') !== 'yes') return ['blocked' => false, 'html' => ''];

    $mode = $attr['ideaa_lock_mode'] ?? 'password';

    $post = get_post();
    if (!$post) return ['blocked' => false, 'html' => ''];
    $post_id = $post->ID;

    $lock_id = trim((string)($attr['ideaa_lock_id'] ?? ''));
    if ($lock_id === '') $lock_id = $this->derive_lock_id($post_id, $attr);

    if ($mode === 'roles') {
      // the output depends on the visitor's role either way
      $this->set_no_cache_headers();
      if ($this->user_has_access($attr)) return ['blocked' => false, 'html' => ''];
      $behavior = $attr['ideaa_lock_roles_behavior'] ?? 'show';
      if ($behavior === 'hide') return ['blocked' => true, 'html' => ''];
      return ['blocked' => true, 'html' => $this->lock_form_html($post_id, $lock_id, $attr, 'roles')];
    }

    if ($this->is_unlocked($post_id, $lock_id, $attr)) {
      $this->set_no_cache_headers();
      return ['blocked' => false, 'html' => ''];
    }

    $passwords = $this->parse_passwords($attr['ideaa_lock_password'] ?? '');
    if (empty($passwords)) return ['blocked' => false, 'html' => ''];

    $this->set_no_cache_headers();
    return ['blocked' => true, 'html' => $this->lock_form_html($post_id, $lock_id, $attr, 'password')];
  }

  public function maybe_lock_row_pre($return, $tag, $attr, $m) {
    if (!$this->is_row_tag($tag)) return $return;
    $res = $this->maybe_block_row($attr);
    return $res['blocked'] ? $res['html'] : $return;
  }

  public function maybe_lock_row_post($output, $tag, $attr, $m) {
    if (!$this->is_row_tag($tag)) return $output;
    $res = $this->maybe_block_row($attr);
    return $res['blocked'] ? $res['html'] : $output;
  }

  public function inline_css() { ?>
    <style>
      .ideaa-row-lock { padding: 1.5rem; border: 1px solid rgba(0,0,0,.08); border-radius: 12px; background: rgba(0,0,0,.02); }
      .ideaa-row-lock-form { display: grid; gap: .65rem; }
      .ideaa-row-lock-title { margin: 0; }
      .ideaa-row-lock-text { margin: 0; opacity: .9; }
      .ideaa-row-lock-error { color: #b00020; margin: .1rem 0 .3rem; }
      .ideaa-row-lock-input-wrap { display: flex; align-items: center; gap: .5rem; }
      .ideaa-row-lock-toggle { font-size: .9em; cursor: pointer; user-select: none; display: inline-flex; align-items: center; gap: .35rem; }
      .ideaa-row-lock-checkbox { width: 16px; height: 16px; border: 1px solid #666; -webkit-appearance: auto; appearance: auto; accent-color: #111827; background-color: #fff; }
      .ideaa-row-lock-input { width: 100%; max-width: 360px; padding: .6rem .8rem; border: 1px solid #cbd5e1; border-radius: 10px; background: #fff; }
      .ideaa-row-lock-button-row { margin-top: .25rem; display: flex; }
      .ideaa-row-lock-button { padding: .6rem 1rem; border: 0; border-radius: 10px; cursor: pointer; background: #111827; color: #fff; }
    </style>
  <?php }
}

endif;

add_action('plugins_loaded', function () { new IDEAA_WPB_Row_Password_Lock_Simple(); });
