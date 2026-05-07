<?php
/**
 * Plugin Name: WPBakery Row Password Lock
 * Description: Protect WPBakery rows by password or user roles. Features: multiple passwords, insensitive mode, session duration, custom HTML title/text, styling classes, alignment.
 * Author: Martin Andersen
 * Version: 0.6.15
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
    'https://github.com/ideaalab/wpb-row-password-lock/',
    __FILE__,
    'wpb-row-password-lock'
);

if (!class_exists('IDEAA_WPB_Row_Password_Lock_Simple')) :

class IDEAA_WPB_Row_Password_Lock_Simple {
  const COOKIE_PREFIX = 'ideaa_row_unlock_';

  public function __construct() {
    add_action('plugins_loaded',       [$this, 'load_textdomain']);
    add_action('vc_after_init',        [$this, 'add_vc_params']);
    add_action('wp_head',              [$this, 'inline_css']);
    add_action('template_redirect',    [$this, 'handle_lock_reset']);
    add_action('template_redirect',    [$this, 'handle_unlock_post']);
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
    $seed = $post_id . '|' . ($attr['ideaa_lock_password'] ?? '') . '|' . ($attr['el_id'] ?? '');
    return substr(md5($seed), 0, 12);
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

  private function rate_limit_key($post_id, $lock_id) {
    // Busca primero la IP real de Cloudflare, luego proxies generales, y finalmente el servidor
    $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    // Si hay varias IPs (ej. proxy), tomamos solo la primera
    $ip = explode(',', $ip)[0];
    return 'ideaa_rl_'.$post_id.'_'.$lock_id.'_'.md5(trim($ip));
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

  private function mk_token_name($post_id, $lock_id) { return self::COOKIE_PREFIX . $post_id . '_' . $lock_id; }
  private function store_token($post_id, $lock_id, $token, $ttl) { set_transient('ideaa_tok_'.$post_id.'_'.$lock_id.'_'.$token, 1, $ttl); }
  private function has_token($post_id, $lock_id, $token) { return (bool) get_transient('ideaa_tok_'.$post_id.'_'.$lock_id.'_'.$token); }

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

        $name = $this->mk_token_name($post_id, $lock_id);
        $old_token = sanitize_text_field($_COOKIE[$name] ?? '');
        if ($old_token !== '') {
          delete_transient('ideaa_tok_' . $post_id . '_' . $lock_id . '_' . $old_token);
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
    $name  = $this->mk_token_name($post_id, $lock_id);
    $this->store_token($post_id, $lock_id, $token, $ttl);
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

  private function is_unlocked($post_id, $lock_id) {
    $name = $this->mk_token_name($post_id, $lock_id);
    $tok = sanitize_text_field($_COOKIE[$name] ?? '');
    return ($tok !== '') && $this->has_token($post_id, $lock_id, $tok);
  }

  /**
   * Prevent caching for pages with password-locked content.
   * Integrates with LiteSpeed Cache, WP Super Cache, W3TC, and sends
   * standard Cache-Control headers so Cloudflare and proxies don't cache.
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
      header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
      header('Pragma: no-cache');
    }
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
      if ($this->user_has_access($attr)) return ['blocked' => false, 'html' => ''];
      $behavior = $attr['ideaa_lock_roles_behavior'] ?? 'show';
      if ($behavior === 'hide') return ['blocked' => true, 'html' => ''];
      return ['blocked' => true, 'html' => $this->lock_form_html($post_id, $lock_id, $attr, 'roles')];
    }

    if ($this->is_unlocked($post_id, $lock_id)) {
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
