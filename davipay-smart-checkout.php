<?php
/**
 * Plugin Name: Davipay Smart Checkout
 * Description: Shortcode + UI + Davipay Smart Checkout v2 usando sessionId (Apify). Panel de ajustes. Compatible con Elementor.
 * Version: 1.3.85
 * Author: Daniel Rozo
 * Author URI: https://danielrozo.com/
 */

if (!defined('ABSPATH'))
  exit;

define('DAVIPAY_SCS_OPT_KEY', 'davipay_scs_settings');
define('DAVIPAY_SCS_TRM_TRANSIENT', 'davipay_scs_trm_today');
define('DAVIPAY_SCS_VERSION', '1.3.85');
define('DAVIPAY_SCS_GITHUB_REPO', 'danielrozocom/davipay-smart-checkout');

require_once plugin_dir_path(__FILE__) . 'includes/interface-payment-gateway.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-davipay-gateway.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-trm-service.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-ajax-handler.php';

(new Davipay_SCS_Ajax_Handler(new Davipay_SCS_Gateway()))->register();

/**
 * GitHub Auto-Updater
 * Hooks into WordPress's update mechanism to detect newer releases on GitHub.
 * When a new tag (e.g. v1.2.4) is published in the repo, WordPress will show
 * the "Update available" notice and allow one-click updating from the Plugins page.
 */
add_filter('pre_set_site_transient_update_plugins', 'davipay_scs_check_github_update');
function davipay_scs_check_github_update($transient)
{
  if (empty($transient->checked))
    return $transient;

  $plugin_slug = plugin_basename(__FILE__);
  if (!empty($_GET['force-check'])) {
    delete_transient('davipay_scs_github_main_info');
  }
  $remote_info = get_transient('davipay_scs_github_main_info');

  if ($remote_info === false) {
    $api_url  = 'https://api.github.com/repos/' . DAVIPAY_SCS_GITHUB_REPO . '/contents/davipay-smart-checkout.php?ref=main';
    $response = wp_remote_get($api_url, [
      'timeout' => 10,
      'headers' => [
        'User-Agent'    => 'WordPress/' . get_bloginfo('version') . '; ' . home_url(),
        'Accept'        => 'application/vnd.github.raw+json',
        'Cache-Control' => 'no-cache',
      ],
    ]);

    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
      $raw_url  = 'https://raw.githubusercontent.com/' . DAVIPAY_SCS_GITHUB_REPO . '/main/davipay-smart-checkout.php?t=' . time();
      $response = wp_remote_get($raw_url, [
        'timeout' => 10,
        'headers' => [
          'User-Agent'    => 'WordPress/' . get_bloginfo('version') . '; ' . home_url(),
          'Cache-Control' => 'no-cache',
        ],
      ]);
    }

    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200)
      return $transient;

    $body = wp_remote_retrieve_body($response);
    if (!preg_match('/^\s*\*\s*Version:\s*([^\r\n]+)/m', $body, $m))
      return $transient;

    $remote_info = [
      'version' => trim($m[1]),
      'package' => 'https://github.com/' . DAVIPAY_SCS_GITHUB_REPO . '/archive/refs/heads/main.zip',
    ];
    set_transient('davipay_scs_github_main_info', $remote_info, 6 * HOUR_IN_SECONDS);
  }

  $latest_version = $remote_info['version'] ?? '0.0.0';

  if (!version_compare($latest_version, DAVIPAY_SCS_VERSION, '>')) {
    $transient->no_update[$plugin_slug] = (object) [
      'id'          => $plugin_slug,
      'slug'        => 'davipay-smart-checkout',
      'plugin'      => $plugin_slug,
      'new_version' => DAVIPAY_SCS_VERSION,
      'url'         => 'https://github.com/' . DAVIPAY_SCS_GITHUB_REPO . '/releases',
      'package'     => '',
    ];
    return $transient;
  }

  $transient->response[$plugin_slug] = (object) [
    'slug'        => 'davipay-smart-checkout',
    'plugin'      => $plugin_slug,
    'new_version' => $latest_version,
    'url'         => 'https://github.com/' . DAVIPAY_SCS_GITHUB_REPO . '/releases',
    'package'     => $remote_info['package'],
    'icons'       => [],
    'banners'     => [],
    'requires'    => '5.8',
    'tested'      => '6.8',
    'requires_php'=> '7.4',
  ];

  return $transient;
}

add_action('upgrader_process_complete', function ($upgrader, $options) {
  if (($options['action'] ?? '') !== 'update' || ($options['type'] ?? '') !== 'plugin')
    return;
  $remote_info = get_transient('davipay_scs_github_main_info');
  if (!empty($remote_info['sha'])) {
    update_option('davipay_scs_installed_sha', $remote_info['sha'], false);
  }
}, 10, 2);

/**
 * Fix folder name after upgrade.
 * GitHub's zipball extracts to a folder like "danielrozocom-davipay-smart-checkout-abc1234".
 * This filter renames it to the correct "davipay-smart-checkout" so WordPress doesn't lose the plugin path.
 */
add_filter('upgrader_source_selection', 'davipay_scs_fix_upgrade_folder', 10, 4);
function davipay_scs_fix_upgrade_folder($source, $remote_source, $upgrader, $hook_extra)
{
  if (!isset($hook_extra['plugin']) || strpos($hook_extra['plugin'], 'davipay-smart-checkout') === false)
    return $source;

  $target_dir = dirname($hook_extra['plugin']);
  if (empty($target_dir) || $target_dir === '.') {
    $target_dir = 'davipay-smart-checkout';
  }
  $correct_folder = trailingslashit(dirname($source)) . trailingslashit($target_dir);

  if (basename(untrailingslashit($source)) !== $target_dir) {
    global $wp_filesystem;
    if ($wp_filesystem->move($source, $correct_folder)) {
      return $correct_folder;
    }
  }

  return $source;
}

/**
 * Add "Comprobar actualizaciones" link in the Plugins list row.
 */
add_filter('plugin_row_meta', 'davipay_scs_plugin_row_meta', 10, 2);
function davipay_scs_plugin_row_meta($links, $file)
{
  if ($file !== plugin_basename(__FILE__))
    return $links;

  $url = wp_nonce_url(
    admin_url('plugins.php?davipay_scs_check_update=1'),
    'davipay_scs_check_update_nonce'
  );
  $links[] = '<a href="' . esc_url($url) . '">Comprobar actualizaciones</a>';
  return $links;
}

/**
 * Handle manual update check from the Plugins page.
 */
add_action('admin_init', 'davipay_scs_handle_manual_update_check');
function davipay_scs_handle_manual_update_check()
{
  if (!isset($_GET['davipay_scs_check_update']) || !current_user_can('update_plugins'))
    return;

  check_admin_referer('davipay_scs_check_update_nonce');

  delete_transient('davipay_scs_github_main_info');
  delete_transient('davipay_scs_github_tags');
  delete_site_transient('update_plugins');
  wp_update_plugins();

  wp_safe_redirect(admin_url('plugins.php?davipay_scs_checked=1'));
  exit;
}

add_action('admin_notices', 'davipay_scs_manual_update_notice');
function davipay_scs_manual_update_notice()
{
  if (!isset($_GET['davipay_scs_checked']))
    return;

  $transient = get_site_transient('update_plugins');
  $slug = plugin_basename(__FILE__);
  if (!empty($transient->response[$slug])) {
    $new_ver = esc_html($transient->response[$slug]->new_version);
    echo '<div class="notice notice-info is-dismissible"><p><strong>Davipay Smart Checkout:</strong> Hay una nueva versión disponible (v' . $new_ver . ').</p></div>';
  } else {
    echo '<div class="notice notice-success is-dismissible"><p><strong>Davipay Smart Checkout:</strong> Ya tienes la última versión instalada (v' . esc_html(DAVIPAY_SCS_VERSION) . ').</p></div>';
  }
}

/**
 * Show plugin info popup in WordPress (Detalles de la versión link).
 */
add_filter('plugins_api', 'davipay_scs_plugin_info', 20, 3);
function davipay_scs_plugin_info($res, $action, $args)
{
  if ($action !== 'plugin_information' || !isset($args->slug) || $args->slug !== 'davipay-smart-checkout')
    return $res;

  $api_url  = 'https://api.github.com/repos/' . DAVIPAY_SCS_GITHUB_REPO . '/tags';
  $response = wp_remote_get($api_url, [
    'timeout' => 10,
    'headers' => [
      'Accept'     => 'application/vnd.github+json',
      'User-Agent' => 'WordPress/' . get_bloginfo('version'),
    ],
  ]);

  if (is_wp_error($response))
    return $res;

  $tags = json_decode(wp_remote_retrieve_body($response), true);
  if (empty($tags) || !is_array($tags))
    return $res;

  $latest_tag = null;
  $latest_version = '0.0.0';

  foreach ($tags as $tag) {
    $ver = ltrim($tag['name'], 'v');
    if (version_compare($ver, $latest_version, '>')) {
      $latest_version = $ver;
      $latest_tag = $tag;
    }
  }

  $version = $latest_tag ? $latest_version : DAVIPAY_SCS_VERSION;
  $zip_url = $latest_tag ? $latest_tag['zipball_url'] : '';

  return (object) [
    'name'          => 'Davipay Smart Checkout',
    'slug'          => 'davipay-smart-checkout',
    'version'       => $version,
    'author'        => '<a href="https://danielrozo.com/">Daniel Rozo</a>',
    'homepage'      => 'https://github.com/' . DAVIPAY_SCS_GITHUB_REPO,
    'requires'      => '5.8',
    'tested'        => '6.8',
    'requires_php'  => '7.4',
    'sections'      => [
      'description' => 'Plugin para integrar Davipay Smart Checkout v2 en WordPress.',
      'changelog'   => 'Ver historial de cambios en GitHub: https://github.com/' . DAVIPAY_SCS_GITHUB_REPO . '/blob/main/readme.txt',
    ],
    'download_link' => $zip_url,
  ];
}

/** Add "Ajustes" link in Plugins list */
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
  $url = admin_url('options-general.php?page=davipay-smart-checkout');
  array_unshift($links, '<a href="' . esc_url($url) . '">Ajustes</a>');
  return $links;
});



/**
 * Hardening for guest caches / optimizers (Cloudflare Rocket Loader, Autoptimize, LiteSpeed)
 * Adds attributes to prevent delaying/deferring critical scripts.
 */
add_filter('script_loader_tag', function ($tag, $handle, $src) {
  if (in_array($handle, ['davipay-checkout-v2', 'davipay-sc'], true)) {
    // Cloudflare Rocket Loader
    if (strpos($tag, 'data-cfasync') === false) {
      $tag = str_replace('<script ', '<script data-cfasync="false" ', $tag);
    }
    // Autoptimize (and some others)
    if (strpos($tag, 'data-noptimize') === false) {
      $tag = str_replace('<script ', '<script data-noptimize="1" ', $tag);
    }
    // WP Rocket (Delay JS) - best effort
    if (strpos($tag, 'data-rocketlazyloadscript') === false) {
      $tag = str_replace('<script ', '<script data-rocketlazyloadscript="false" ', $tag);
    }

    // LiteSpeed / generic
    if (strpos($tag, 'data-no-optimize') === false) {
      $tag = str_replace('<script ', '<script data-no-optimize="1" ', $tag);
    }
  }
  return $tag;
}, 10, 3);





/**
 * Fuente TRM (Socrata / datos.gov.co) con Fallback (DolarApi.com)
 * Dev docs (Socrata): https://dev.socrata.com/
 * Dataset TRM: https://www.datos.gov.co/Econom-a-y-Finanzas/TRM/ceyp-9c7c
 */
function davipay_scs_fetch_trm()
{
  return (new Davipay_SCS_TRM_Service(DAVIPAY_SCS_TRM_TRANSIENT))->fetch_remote();
}

function davipay_scs_get_trm_today()
{
  $cached = get_transient(DAVIPAY_SCS_TRM_TRANSIENT);
  if (is_array($cached) && !empty($cached['trm']) && floatval($cached['trm']) > 0)
    return $cached;

  $data = davipay_scs_fetch_trm();
  if (is_wp_error($data)) {
    // Fallback: usar el último valor guardado en base de datos
    $last = get_option('davipay_scs_trm_last', null);
    if (is_array($last) && !empty($last['trm']) && floatval($last['trm']) > 0) {
      // Guardar el fallback temporalmente por 1 hora para evitar reintentos lentos en cada recarga
      set_transient(DAVIPAY_SCS_TRM_TRANSIENT, $last, HOUR_IN_SECONDS);
      return $last;
    }
    // Último recurso (quemado)
    $resort = ['trm' => 4000, 'vigenciadesde' => '', 'fetched_at' => time()];
    set_transient(DAVIPAY_SCS_TRM_TRANSIENT, $resort, HOUR_IN_SECONDS);
    return $resort;
  }

  set_transient(DAVIPAY_SCS_TRM_TRANSIENT, $data, DAY_IN_SECONDS);
  update_option('davipay_scs_trm_last', $data, false);
  return $data;
}

function davipay_scs_defaults()
{
  $trm = davipay_scs_get_trm_today();
  $trm_value = floatval($trm['trm'] ?? 4000);
  if ($trm_value <= 0) {
    $trm_value = 4000;
  }

  $copMin = 5000;
  $copMax = 5000000;

  // Default USD bounds derived from COP bounds / TRM
  $usdMin = ceil(($copMin / $trm_value) * 100) / 100;
  $usdMax = floor(($copMax / $trm_value) * 100) / 100;

  return [
    'mode' => 'onpage',          // desktop: onpage | standard
    'test' => 1,                 // 1 | 0
    'button_text' => 'Pagar con Davipay',
    'button_style' => 'simple',

    // Pago (payload a Davipay)
    'payment_name' => 'Pago',
    'payment_description' => 'Pago en {site_name}',
    'url_response' => '', // Nuevo campo para URL de respuesta
    'methods_disable' => [], // Códigos de medios de pago a deshabilitar (ej: CASH, PSE, DP)

    'default_currency' => 'COP', // COP | USD
    'show_currency' => 1,        // 1 | 0

    'primary_color' => '#0d6efd',

    // Davipay keys (configured in admin)
    'davipay_public_key' => '',
    'davipay_private_key' => '',

    // Fonts: google preset or custom link
    'font_mode' => 'google',     // google | custom
    'google_font' => 'Poppins',  // preset
    'custom_font_name' => '',
    'custom_font_css_url' => '',

    // Limits
    'cop_min' => $copMin,
    'cop_max' => $copMax,
    'usd_min' => $usdMin,
    'usd_max' => $usdMax,
    'auto_usd_limits' => 1,
  ];
}

function davipay_scs_get_settings()
{
  $saved = get_option(DAVIPAY_SCS_OPT_KEY, []);
  if (!is_array($saved))
    $saved = [];
  $settings = array_merge(davipay_scs_defaults(), $saved);

  // USD automático siempre activo: recalcular dinámicamente según la TRM actual
  $settings['auto_usd_limits'] = 1;
  $trm = davipay_scs_get_trm_today();
  $trm_value = floatval($trm['trm'] ?? 4000);
  if ($trm_value <= 0) {
    $trm_value = 4000;
  }
  $settings['usd_min'] = ceil(($settings['cop_min'] / $trm_value) * 100) / 100;
  $settings['usd_max'] = floor(($settings['cop_max'] / $trm_value) * 100) / 100;

  // Asegurar que min <= max
  if ($settings['usd_min'] > $settings['usd_max']) {
    $settings['usd_min'] = $settings['usd_max'];
  }

  return $settings;
}

/** Admin settings page */
add_action('admin_enqueue_scripts', function ($hook) {
  // Only on Settings -> Davipay Smart Checkout
  if ($hook !== 'settings_page_davipay-smart-checkout')
    return;
  wp_enqueue_style('wp-color-picker');
  wp_enqueue_style('davipay-sc-admin', plugins_url('admin/admin.css', __FILE__), [], DAVIPAY_SCS_VERSION);
  wp_enqueue_script('wp-color-picker');
  wp_enqueue_script('davipay-sc-admin', plugins_url('admin/admin.js', __FILE__), ['wp-color-picker'], DAVIPAY_SCS_VERSION, true);
});

add_action('admin_menu', function () {
  add_options_page(
    'Davipay Smart Checkout',
    'Davipay Smart Checkout',
    'manage_options',
    'davipay-smart-checkout',
    'davipay_scs_render_settings_page'
  );
});

add_action('admin_init', function () {
  register_setting('davipay_scs_group', DAVIPAY_SCS_OPT_KEY, 'davipay_scs_sanitize_settings');

  add_settings_section(
    'davipay_scs_main',
    'Ajustes Generales',
    function () {

      $trm = davipay_scs_get_trm_today();
      $trmValue = floatval($trm['trm'] ?? 0);
      $trmText = $trmValue ? number_format($trmValue, 2, ',', '.') : '—';
      $vig = !empty($trm['vigenciadesde']) ? $trm['vigenciadesde'] : '—';

      // Formatting date nicely
      $fetchedTs = 0;
      if (isset($trm['fetched_at'])) {
        $fetchedTs = is_numeric($trm['fetched_at']) ? intval($trm['fetched_at']) : strtotime((string) $trm['fetched_at']);
      }
      $dateStr = '—';
      if ($fetchedTs) {
        $days = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
        $months = ['', 'ENE', 'FEB', 'MAR', 'ABR', 'MAY', 'JUN', 'JUL', 'AGO', 'SEP', 'OCT', 'NOV', 'DIC'];
        $w = (int) (function_exists('wp_date') ? wp_date('w', $fetchedTs) : date_i18n('w', $fetchedTs));
        $d = function_exists('wp_date') ? wp_date('d', $fetchedTs) : date_i18n('d', $fetchedTs);
        $n = (int) (function_exists('wp_date') ? wp_date('n', $fetchedTs) : date_i18n('n', $fetchedTs));
        $y = function_exists('wp_date') ? wp_date('Y', $fetchedTs) : date_i18n('Y', $fetchedTs);
        $t = function_exists('wp_date') ? wp_date('h:i:s', $fetchedTs) : date_i18n('h:i:s', $fetchedTs);
        $a = (function_exists('wp_date') ? wp_date('A', $fetchedTs) : date_i18n('A', $fetchedTs)) === 'AM' ? 'A.M.' : 'P.M.';
        $dateStr = $days[$w] . ' ' . $d . '/' . $months[$n] . '/' . $y . ' - ' . $t . ' ' . $a;
      }

      // Current mode detection for display
      $s = davipay_scs_get_settings();
      $isTest = (int) $s['test'] === 1;

      ?>
    <div class="davipay-sc-admin-grid">
      <!-- Status Card -->
      <div class="davipay-sc-card">
        <h2>
          <span class="dashicons dashicons-chart-line"></span> Estado del Sistema
        </h2>
        <div style="margin: 20px 0;">
          <div style="display:flex; justify-content:space-between; margin-bottom:12px; align-items:center;">
            <strong>TRM Actual (COP/USD):</strong>
            <span class="davipay-sc-pill davipay-sc-badge-ok">$<?php echo esc_html($trmText); ?></span>
          </div>
          <div style="display:flex; justify-content:space-between; margin-bottom:12px; align-items:center;">
            <strong>Última Actualización:</strong>
            <span class="davipay-sc-admin-small"><?php echo esc_html($dateStr); ?></span>
          </div>
          <div style="display:flex; justify-content:space-between; margin-bottom:12px; align-items:center;">
            <strong>Acciones:</strong>
            <button type="button" class="button button-secondary button-small" id="davipay-sc-refresh-trm" style="margin: 0; line-height: 1.5; height: 26px; display: inline-flex; align-items: center; justify-content: center; gap: 4px;">
              <span class="dashicons dashicons-update" style="font-size:14px; width:14px; height:14px;"></span> Actualizar ahora
            </button>
          </div>
          <div style="display:flex; justify-content:space-between; align-items:center;">
            <strong>Fuente:</strong>
            <a href="https://www.datos.gov.co/Econom-a-y-Finanzas/TRM/ceyp-9c7c" target="_blank"
              style="text-decoration:none;font-size:13px;">datos.gov.co ↗</a>
          </div>
        </div>
        <p class="davipay-sc-muted">Los límites en USD se calculan automáticamente con esta tasa.</p>
      </div>

      <!-- Usage Card -->
      <div class="davipay-sc-card">
        <h2>
          <span class="dashicons dashicons-shortcode"></span> Integración Rápida
        </h2>
        <p>Copia y pega este shortcode en cualquier página o widget de Elementor:</p>

        <code id="davipay-sc-shortcode">[davipay_smart_checkout]</code>

        <div style="text-align:center; margin-top:15px;">
          <button type="button" class="button button-secondary" id="davipay-sc-copy-shortcode">
            <span class="dashicons dashicons-admin-page" style="line-height:1.3;"></span> Copiar al portapapeles
          </button>
        </div>
      </div>

      <!-- Response Shortcode Card -->
      <div class="davipay-sc-card">
        <h2>
          <span class="dashicons dashicons-yes-alt"></span> Página de Respuesta
        </h2>
        <p>Pega este shortcode en tu página de confirmación para mostrar el resumen del pago:</p>

        <code id="davipay-sc-shortcode-response" style="display:block;background:#09090b;color:#e4e4e7;padding:10px 14px;border-radius:6px;font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:13px;margin:10px 0;text-align:center;border:1px solid #27272a;">[davipay_response]</code>

        <div style="text-align:center; margin-top:15px;">
          <button type="button" class="button button-secondary" onclick="navigator.clipboard.writeText('[davipay_response]');this.textContent='¡Copiado!';setTimeout(()=>this.textContent='Copiar al portapapeles',1500);">
            <span class="dashicons dashicons-admin-page" style="line-height:1.3;"></span> Copiar al portapapeles
          </button>
        </div>
      </div>
    </div>

    <div
      style="background:#fff; padding:20px 24px; border-radius:8px; border:1px solid #e4e4e7; border-left:4px solid #18181b; box-shadow:0 1px 2px rgba(0,0,0,0.03); margin-bottom:24px;">
      <h3 style="margin:0 0 10px; font-size:15px; font-weight:600;">Primeros pasos</h3>
      <ol style="margin:0 0 0 20px; color:#52525b; font-size:13px; line-height:1.7;">
        <li>Configura tus <strong>Credenciales</strong> (Public & Private Key) abajo.</li>
        <li>Define si estás en <strong>Pruebas</strong> o <strong>Producción</strong>.</li>
        <li>Pega <code>[davipay_smart_checkout]</code> en tu página de pagos.</li>
        <li>Pega <code>[davipay_response]</code> en tu página de confirmación y pon su URL en <strong>URL de respuesta</strong>.</li>
      </ol>
    </div>
    <?php
    },
    'davipay-smart-checkout'
  );

  // Credenciales y entorno
  add_settings_field('davipay_keys', 'Credenciales Davipay', 'davipay_scs_field_davipay_keys', 'davipay-smart-checkout', 'davipay_scs_main');
  add_settings_field('test', 'Entorno', 'davipay_scs_field_test', 'davipay-smart-checkout', 'davipay_scs_main');
  add_settings_field('mode', 'Modo (desktop)', 'davipay_scs_field_mode', 'davipay-smart-checkout', 'davipay_scs_main');

  // Botón y apariencia
  add_settings_field('button_text', 'Botón de pago', 'davipay_scs_field_button', 'davipay-smart-checkout', 'davipay_scs_main');
  add_settings_field('primary_color', 'Color del botón', 'davipay_scs_field_primary', 'davipay-smart-checkout', 'davipay_scs_main');
  add_settings_field('font_mode', 'Fuente', 'davipay_scs_field_font_mode', 'davipay-smart-checkout', 'davipay_scs_main');

  // Datos de la transacción
  add_settings_field('payment_name', 'Nombre del pago', 'davipay_scs_field_payment_name', 'davipay-smart-checkout', 'davipay_scs_main');
  add_settings_field('payment_description', 'Descripción del pago', 'davipay_scs_field_payment_description', 'davipay-smart-checkout', 'davipay_scs_main');
  add_settings_field('url_response', 'URL de Respuesta', 'davipay_scs_field_url_response', 'davipay-smart-checkout', 'davipay_scs_main');
  add_settings_field('methods_disable', 'Medios de pago deshabilitados', 'davipay_scs_field_methods_disable', 'davipay-smart-checkout', 'davipay_scs_main');

  // Divisa y límites
  add_settings_field('default_currency', 'Divisa por defecto', 'davipay_scs_field_currency', 'davipay-smart-checkout', 'davipay_scs_main');
  add_settings_field('show_currency', 'Mostrar selector de divisa', 'davipay_scs_field_show_currency', 'davipay-smart-checkout', 'davipay_scs_main');
  add_settings_field('limits', 'Límites de Pago (Mínimo y Máximo)', 'davipay_scs_field_limits', 'davipay-smart-checkout', 'davipay_scs_main');
  add_settings_field('auto_usd_limits', 'USD (automático)', 'davipay_scs_field_auto_usd_limits_forced', 'davipay-smart-checkout', 'davipay_scs_main');
});

function davipay_scs_is_hex_color($c)
{
  return is_string($c) && preg_match('/^#[0-9A-Fa-f]{6}$/', $c);
}

function davipay_scs_sanitize_settings($input)
{
  // Force TRM refresh when saving settings so calculations use latest data
  delete_transient(DAVIPAY_SCS_TRM_TRANSIENT);

  $d = davipay_scs_defaults();
  $out = [];

  $mode = isset($input['mode']) ? sanitize_text_field($input['mode']) : $d['mode'];
  $out['mode'] = in_array($mode, ['onpage', 'standard'], true) ? $mode : $d['mode'];

  // Fix test/production mode logic
  if (isset($input['test'])) {
    $out['test'] = ((int) $input['test'] === 1) ? 1 : 0;
  } else {
    $out['test'] = $d['test'];
  }
  $out['button_text'] = isset($input['button_text']) ? sanitize_text_field($input['button_text']) : $d['button_text'];
  $allowed_btn_styles = array_merge(['simple'], array_keys(davipay_scs_button_image_options()));
  $out['button_style'] = (isset($input['button_style']) && in_array($input['button_style'], $allowed_btn_styles, true)) ? $input['button_style'] : $d['button_style'];

  $out['payment_name'] = isset($input['payment_name']) ? sanitize_text_field($input['payment_name']) : $d['payment_name'];
  $out['payment_description'] = isset($input['payment_description']) ? sanitize_text_field($input['payment_description']) : $d['payment_description'];
  $out['url_response'] = isset($input['url_response']) ? esc_url_raw($input['url_response']) : $d['url_response'];

  $primary = isset($input['primary_color']) ? trim(sanitize_text_field($input['primary_color'])) : $d['primary_color'];
  $out['primary_color'] = davipay_scs_is_hex_color($primary) ? $primary : $d['primary_color'];

  $out['davipay_public_key'] = isset($input['davipay_public_key']) ? trim(sanitize_text_field($input['davipay_public_key'])) : $d['davipay_public_key'];
  $out['davipay_private_key'] = isset($input['davipay_private_key']) ? trim(sanitize_text_field($input['davipay_private_key'])) : $d['davipay_private_key'];

  // Font handling
  $fontMode = isset($input['font_mode']) ? sanitize_text_field($input['font_mode']) : $d['font_mode'];
  $out['font_mode'] = in_array($fontMode, ['google', 'custom'], true) ? $fontMode : $d['font_mode'];

  $googleFont = isset($input['google_font']) ? sanitize_text_field($input['google_font']) : $d['google_font'];
  $allowed = ['Poppins', 'Inter', 'Nunito', 'Roboto', 'Montserrat', 'Open Sans'];
  $out['google_font'] = in_array($googleFont, $allowed, true) ? $googleFont : $d['google_font'];

  $out['custom_font_name'] = isset($input['custom_font_name']) ? sanitize_text_field($input['custom_font_name']) : '';
  $out['custom_font_css_url'] = isset($input['custom_font_css_url']) ? esc_url_raw($input['custom_font_css_url']) : '';

  $currency = isset($input['default_currency']) ? strtoupper(sanitize_text_field($input['default_currency'])) : $d['default_currency'];
  $out['default_currency'] = in_array($currency, ['COP', 'USD'], true) ? $currency : $d['default_currency'];

  $out['show_currency'] = isset($input['show_currency']) ? 1 : 0;

  $methods_disable = [];
  if (!empty($input['methods_disable']) && is_array($input['methods_disable'])) {
    foreach ($input['methods_disable'] as $m) {
      $code = strtoupper(preg_replace('/[^A-Za-z0-9_]/', '', sanitize_text_field($m)));
      if ($code !== '') {
        $methods_disable[] = $code;
      }
    }
  }
  $out['methods_disable'] = array_values(array_unique($methods_disable));

  // Limits
  $cop_min_raw = isset($input['cop_min']) ? sanitize_text_field($input['cop_min']) : '';
  $cop_min_clean = str_replace('.', '', $cop_min_raw);
  $cop_min_clean = str_replace(',', '.', $cop_min_clean);
  $out['cop_min'] = $cop_min_raw !== '' ? max(0, floatval($cop_min_clean)) : $d['cop_min'];

  $cop_max_raw = isset($input['cop_max']) ? sanitize_text_field($input['cop_max']) : '';
  $cop_max_clean = str_replace('.', '', $cop_max_raw);
  $cop_max_clean = str_replace(',', '.', $cop_max_clean);
  $out['cop_max'] = $cop_max_raw !== '' ? max(0, floatval($cop_max_clean)) : $d['cop_max'];


  // USD automático siempre activo: se calcula desde COP usando la TRM del día
  $out['auto_usd_limits'] = 1;

  $trm = davipay_scs_get_trm_today();
  $trm_value = floatval($trm['trm'] ?? 4000);
  if ($trm_value <= 0)
    $trm_value = 4000;

  $out['usd_min'] = ceil(($out['cop_min'] / $trm_value) * 100) / 100;
  $out['usd_max'] = floor(($out['cop_max'] / $trm_value) * 100) / 100;


  // Ensure min <= max
  if ($out['cop_min'] > $out['cop_max'])
    $out['cop_min'] = $out['cop_max'];
  if ($out['usd_min'] > $out['usd_max'])
    $out['usd_min'] = $out['usd_max'];

  return $out;
}

function davipay_scs_render_settings_page()
{
  if (!current_user_can('manage_options'))
    return; ?>
  <div class="wrap davipay-sc-admin-wrap">
    <div class="davipay-sc-admin-header">
      <div class="davipay-sc-admin-header-brand">
        <img src="https://www.davipay.com/wp-content/uploads/header/davipay-logo-fondo-negro.svg" alt="Davipay" />
        <h1>Smart Checkout</h1>
      </div>
      <span class="davipay-sc-pill">v<?php echo esc_html(DAVIPAY_SCS_VERSION); ?></span>
    </div>
    <div class="davipay-sc-tabs" style="display:inline-flex;flex-wrap:wrap;gap:4px;background:#f4f4f5;padding:4px;border-radius:8px;border:1px solid #e4e4e7;margin-bottom:20px;">
      <button type="button" class="davipay-sc-tab is-active" data-tab="settings" style="padding:7px 14px;border:0;border-radius:6px;font-size:13px;font-weight:500;cursor:pointer;background:#fff;color:#09090b;box-shadow:0 1px 2px rgba(0,0,0,0.06);">Configuración</button>
      <button type="button" class="davipay-sc-tab" data-tab="preview" style="padding:7px 14px;border:0;border-radius:6px;font-size:13px;font-weight:500;cursor:pointer;background:transparent;color:#71717a;">Vista previa</button>
      <button type="button" class="davipay-sc-tab" data-tab="transactions" style="padding:7px 14px;border:0;border-radius:6px;font-size:13px;font-weight:500;cursor:pointer;background:transparent;color:#71717a;">Transacciones</button>
    </div>

    <div class="davipay-sc-tab-panel" data-panel="settings">
      <form method="post" action="options.php" style="margin-top:0;">
        <?php
        settings_fields('davipay_scs_group');
        do_settings_sections('davipay-smart-checkout');
        submit_button('Guardar cambios');
        ?>
      </form>
    </div>

    <div class="davipay-sc-tab-panel" data-panel="preview" style="display:none;">
      <div class="davipay-sc-card" style="max-width:540px;">
        <h2 style="margin-top:0;">Vista previa del formulario de pago</h2>
        <p style="margin:0 0 14px;font-size:12px;color:#71717a;">Así se ve exactamente el shortcode <code>[davipay_smart_checkout]</code> en tu sitio.</p>
        <?php $s_prev_mode = davipay_scs_get_settings()['mode'] ?? 'onpage';
        if ($s_prev_mode === 'standard'): ?>
          <div style="margin:0 0 14px;padding:10px 12px;border:1px solid #fde68a;border-radius:6px;background:#fffbeb;color:#92400e;font-size:12px;">
            <strong>Nota:</strong> Estás usando el modo <strong>Externo (standard)</strong>; si haces clic en pagar desde aquí, te redirigirá fuera del panel de ajustes.
          </div>
        <?php endif; ?>
        <div style="padding:16px;border:1px solid #e4e4e7;border-radius:8px;background:#fafafa;">
          <?php echo do_shortcode('[davipay_smart_checkout]'); ?>
        </div>
      </div>
    </div>

    <div class="davipay-sc-tab-panel" data-panel="transactions" style="display:none;">

    <?php
    $s_tx = davipay_scs_get_settings();
    $tx_list = [];
    if (!empty($s_tx['davipay_public_key']) && !empty($s_tx['davipay_private_key'])) {
      if (isset($_GET['davipay_refresh_tx'])) {
        delete_transient('davipay_scs_api_tx');
      }
      $tx_list = get_transient('davipay_scs_api_tx');
      if ($tx_list === false) {
        $gw = new Davipay_SCS_Gateway();
        $tk = $gw->get_token($s_tx['davipay_public_key'], $s_tx['davipay_private_key']);
        $tx_list = !is_wp_error($tk) ? $gw->get_transactions($tk, 15) : [];
        set_transient('davipay_scs_api_tx', $tx_list, 5 * MINUTE_IN_SECONDS);
      }
    }
    if (is_array($tx_list) && !empty($tx_list)): ?>
      <div class="davipay-sc-card" style="margin-top:24px;">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:14px;">
          <h2 style="margin:0;">Últimas transacciones (API Davipay)</h2>
          <a href="<?php echo esc_url(add_query_arg('davipay_refresh_tx', '1') . '#transactions'); ?>" class="button button-secondary">Actualizar</a>
        </div>
        <div style="overflow-x:auto;">
          <table style="width:100%;border-collapse:collapse;font-size:13px;text-align:left;">
            <thead>
              <tr style="border-bottom:1px solid #e4e4e7;color:#71717a;">
                <th style="padding:10px 8px;font-weight:500;">Referencia</th>
                <th style="padding:10px 8px;font-weight:500;">Monto</th>
                <th style="padding:10px 8px;font-weight:500;">Estado</th>
                <th style="padding:10px 8px;font-weight:500;">Método</th>
                <th style="padding:10px 8px;font-weight:500;">Fecha</th>
                <th style="padding:10px 8px;font-weight:500;">Acciones</th>
              </tr>
            </thead>
            <tbody>
              <?php
              $resp_base = trim((string) ($s_tx['url_response'] ?? ''));
              $resp_slug = $resp_base ? trim((string) wp_parse_url($resp_base, PHP_URL_PATH), '/') : 'resultado-transaccion';
              foreach ($tx_list as $tx):
                $ref_val = $tx['referencePayco'] ?? ($tx['ref_payco'] ?? '');
                $amt_val = $tx['amount'] ?? '';
                $cur_val = strtoupper((string) ($tx['currency'] ?? 'COP'));
                $fmt_amt = is_numeric($amt_val) ? '$' . number_format((float) $amt_val, $cur_val === 'USD' ? 2 : 0, ',', '.') . ' ' . $cur_val : ($amt_val . ' ' . $cur_val);
                $st_val  = $tx['status'] ?? ($tx['response'] ?? 'Desconocido');
                $met_val = $tx['paymentMethod'] ?? ($tx['franchise'] ?? 'Davipay');
                $dt_val  = $tx['transactionDate'] ?? ($tx['date'] ?? '');
                $fmt_dt  = $dt_val;
                if ($dt_val) {
                  try {
                    $dt_obj = new DateTime((string) $dt_val);
                    $days = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
                    $months = ['', 'ENE', 'FEB', 'MAR', 'ABR', 'MAY', 'JUN', 'JUL', 'AGO', 'SEP', 'OCT', 'NOV', 'DIC'];
                    $has_time = preg_match('/\d{2}:\d{2}/', (string) $dt_val) === 1;
                    $fmt_dt = $days[(int) $dt_obj->format('w')] . ' ' . $dt_obj->format('d') . '/' . $months[(int) $dt_obj->format('n')] . '/' . $dt_obj->format('Y');
                    if ($has_time) {
                      $ampm = $dt_obj->format('A') === 'AM' ? 'A.M.' : 'P.M.';
                      $fmt_dt .= ' - ' . $dt_obj->format('h:i:s') . ' ' . $ampm;
                    }
                  } catch (Exception $e) {
                    $fmt_dt = $dt_val;
                  }
                }
                $is_ok   = stripos((string) $st_val, 'acept') !== false;
                $is_pend = stripos((string) $st_val, 'pend') !== false;
                $bg = $is_ok ? '#ecfdf5' : ($is_pend ? '#fffbeb' : '#fef2f2');
                $fg = $is_ok ? '#065f46' : ($is_pend ? '#92400e' : '#991b1b');
                $davipay_url = 'https://dashboard.davipay.com/transacciones/detalle/' . rawurlencode((string) $ref_val);
                $receipt_url = 'https://dashboard.davipay.com/ver/transaccion/' . rawurlencode((string) $ref_val); ?>
                <tr style="border-bottom:1px solid #f4f4f5;">
                  <td style="padding:10px 8px;font-family:monospace;"><?php echo esc_html($ref_val); ?></td>
                  <td style="padding:10px 8px;font-weight:500;"><?php echo esc_html($fmt_amt); ?></td>
                  <td style="padding:10px 8px;"><span style="padding:3px 9px;border-radius:999px;font-size:11px;font-weight:600;background:<?php echo esc_attr($bg); ?>;color:<?php echo esc_attr($fg); ?>;"><?php echo esc_html($st_val); ?></span></td>
                  <td style="padding:10px 8px;color:#52525b;"><?php echo esc_html($met_val); ?></td>
                  <td style="padding:10px 8px;color:#71717a;"><?php echo esc_html($fmt_dt); ?></td>
                  <td style="padding:10px 8px;white-space:nowrap;">
                    <a href="<?php echo esc_url($davipay_url); ?>" target="_blank" rel="noopener noreferrer" class="button button-secondary" style="height:28px;line-height:26px;padding:0 10px;font-size:12px;">Davipay ↗</a>
                    <a href="<?php echo esc_url($receipt_url); ?>" target="_blank" rel="noopener noreferrer" class="button button-secondary" style="height:28px;line-height:26px;padding:0 10px;font-size:12px;margin-left:4px;">Comprobante</a>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php else: ?>
      <div class="davipay-sc-card">
        <p style="margin:0;color:#71717a;font-size:13px;">No hay transacciones recientes o faltan las credenciales Davipay.</p>
      </div>
    <?php endif; ?>
    </div>
    <script>
    (function(){
      var tabs=document.querySelectorAll('.davipay-sc-tab');
      var panels=document.querySelectorAll('.davipay-sc-tab-panel');
      function activate(target){
        tabs.forEach(function(b){
          var active=b.getAttribute('data-tab')===target;
          b.style.background=active?'#fff':'transparent';
          b.style.color=active?'#09090b':'#71717a';
          b.style.boxShadow=active?'0 1px 2px rgba(0,0,0,0.06)':'none';
        });
        panels.forEach(function(p){
          p.style.display=p.getAttribute('data-panel')===target?'block':'none';
        });
      }
      var initial=(window.location.hash||'').replace('#','');
      if(initial==='settings'||initial==='preview'||initial==='transactions'){
        activate(initial);
      }
      tabs.forEach(function(t){
        t.addEventListener('click',function(){
          var target=t.getAttribute('data-tab');
          if(history.replaceState){history.replaceState(null,'','#'+target);}else{window.location.hash=target;}
          activate(target);
        });
      });
    })();
    </script>
  </div>
<?php }

/** Field renderers */

function davipay_scs_field_davipay_keys()
{
  $s = davipay_scs_get_settings();
  $key = esc_attr(DAVIPAY_SCS_OPT_KEY);

  $hasPub = !empty($s['davipay_public_key']);
  $hasPriv = !empty($s['davipay_private_key']);
  $status = ($hasPub && $hasPriv) ? '✅ Configuradas' : '⚠️ Faltan credenciales';

  ?>
  <div style="max-width:560px;">
    <div style="margin-bottom:10px;"><strong><?php echo esc_html($status); ?></strong></div>

    <label style="display:block; margin:8px 0 6px;"><strong>Public Key</strong></label>
    <input type="text" class="regular-text" name="<?php echo $key; ?>[davipay_public_key]"
      value="<?php echo esc_attr($s['davipay_public_key']); ?>" placeholder="pk_test_..." autocomplete="off" />

    <label style="display:block; margin:10px 0 6px;"><strong>Private Key</strong></label>
    <input id="davipay_private_key" type="password" class="regular-text" name="<?php echo $key; ?>[davipay_private_key]"
      value="<?php echo esc_attr($s['davipay_private_key']); ?>" placeholder="sk_test_..." autocomplete="new-password" />

    <div style="margin-top:8px;">
      <button type="button" class="button"
        onclick="(function(){var i=document.getElementById('davipay_private_key'); if(!i) return; i.type = (i.type==='password'?'text':'password');})();">
        Mostrar / ocultar
      </button>
    </div>

    <p class="description" style="margin-top:10px;">
      La <strong>Private Key</strong> se usa solo en el servidor para crear la sesión. No se expone al navegador.
    </p>
  </div>
<?php }

function davipay_scs_field_mode()
{
  $s = davipay_scs_get_settings(); ?>
  <select name="<?php echo esc_attr(DAVIPAY_SCS_OPT_KEY); ?>[mode]">
    <option value="onpage" <?php selected($s['mode'], 'onpage'); ?>>In-site (onpage)</option>
    <option value="standard" <?php selected($s['mode'], 'standard'); ?>>Externo (standard)</option>
  </select>
  </div>
<?php }


function davipay_scs_field_test()
{
  $s = davipay_scs_get_settings();
  $isTestMode = (int) $s['test'] === 1;
  $pub = $s['davipay_public_key'];
  $priv = $s['davipay_private_key'];

  // Detect mismatch: Production mode BUT using Test keys
  $isTestKey = (strpos($pub, 'pk_test_') === 0) || (strpos($priv, 'sk_test_') === 0);
  $showWarning = !$isTestMode && $isTestKey;
  ?>
  <label style="display:block;margin:4px 0;">
    <input type="radio" name="<?php echo esc_attr(DAVIPAY_SCS_OPT_KEY); ?>[test]" value="1" <?php checked($isTestMode, true); ?> />
    Pruebas (test)
  </label>
  <label style="display:block;margin:4px 0;">
    <input type="radio" name="<?php echo esc_attr(DAVIPAY_SCS_OPT_KEY); ?>[test]" value="0" <?php checked($isTestMode, false); ?> />
    Producción
  </label>

  <?php if ($showWarning): ?>
    <div
      style="background:#fff3cd; color:#856404; padding:8px 12px; border:1px solid #ffeeba; border-radius:4px; margin-top:8px; display:inline-block;">
      <strong>⚠️ Conflicto detectado:</strong> Estás en modo <strong>Producción</strong> pero tus llaves parecen ser de
      <strong>Pruebas</strong> (<code>pk_test_...</code>).
      <br>Si quieres hacer pruebas reales, cambia a modo <strong>Pruebas</strong> arriba.
      <br>Si quieres cobrar dinero real, usa tus llaves de <strong>Producción</strong> (<code>pk_client_...</code>).
    </div>
  <?php endif; ?>

  <p class="description">
    Define si las transacciones son reales (dinero real) o simuladas.
  </p>
<?php }



function davipay_scs_button_image_options()
{
  return [
    'davipay_svg' => plugins_url('assets/button-davipay.svg', __FILE__),
  ];
}

function davipay_scs_field_button()
{
  $s = davipay_scs_get_settings();
  $img_options = davipay_scs_button_image_options(); ?>
  <input type="text" class="regular-text" name="<?php echo esc_attr(DAVIPAY_SCS_OPT_KEY); ?>[button_text]"
    value="<?php echo esc_attr($s['button_text']); ?>"
    oninput="var p=document.getElementById('davipay-sc-btn-preview');if(p)p.textContent=this.value||'Pagar con Davipay';" />
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,210px),1fr));gap:12px;margin-top:14px;max-width:720px;">
    <label style="display:flex;flex-direction:column;gap:10px;padding:12px;border:1px solid #e4e4e7;border-radius:8px;background:#fafafa;cursor:pointer;">
      <span style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:500;color:#09090b;">
        <input type="radio" name="<?php echo esc_attr(DAVIPAY_SCS_OPT_KEY); ?>[button_style]" value="simple" <?php checked($s['button_style'], 'simple'); ?> />
        Botón simple (color y texto)
      </span>
      <span id="davipay-sc-btn-preview" style="display:inline-flex;align-items:center;justify-content:center;padding:10px 18px;border-radius:999px;font-size:13px;font-weight:600;color:#fff;background:<?php echo esc_attr($s['primary_color']); ?>;">
        <?php echo esc_html($s['button_text']); ?>
      </span>
    </label>
    <?php foreach ($img_options as $key => $url):
      $label = $key === 'davipay_svg' ? 'Oficial Davipay (SVG)' : 'Estilo ' . strtoupper($key); ?>
      <label style="display:flex;flex-direction:column;gap:10px;padding:12px;border:1px solid #e4e4e7;border-radius:8px;background:#fafafa;cursor:pointer;">
        <span style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:500;color:#09090b;">
          <input type="radio" name="<?php echo esc_attr(DAVIPAY_SCS_OPT_KEY); ?>[button_style]" value="<?php echo esc_attr($key); ?>" <?php checked($s['button_style'], $key); ?> />
          <?php echo esc_html($label); ?>
        </span>
        <img src="<?php echo esc_url($url); ?>" alt="<?php echo esc_attr($label); ?>" style="max-width:190px;max-height:46px;width:auto;height:auto;display:block;object-fit:contain;" />
      </label>
    <?php endforeach; ?>
  </div>
<?php }


function davipay_scs_field_show_currency_selector()
{
  $s = davipay_scs_get_settings(); ?>
  <label>
    <input type="checkbox" name="<?php echo esc_attr(DAVIPAY_SCS_OPT_KEY); ?>[show_currency_selector]" value="1" <?php checked((int) $s['show_currency_selector'], 1); ?> />
    Mostrar selector de divisa en el formulario
  </label>
  <p class="description">Si lo desactivas, el formulario usará la <strong>Divisa por defecto</strong> y ocultará el
    selector.</p>
<?php }

function davipay_scs_field_primary()
{
  $s = davipay_scs_get_settings();
  $color = esc_attr($s['primary_color']); ?>
  <div style="display:flex;align-items:center;gap:10px;max-width:420px;">
    <input type="color" value="<?php echo $color; ?>" aria-label="Selector de color"
      style="width:40px;height:36px;padding:2px;border:1px solid #e4e4e7;border-radius:6px;background:#fff;cursor:pointer;"
      oninput="this.nextElementSibling.value=this.value;var p=document.getElementById('davipay-sc-btn-preview');if(p)p.style.background=this.value;" />
    <input type="text" class="regular-text" name="<?php echo esc_attr(DAVIPAY_SCS_OPT_KEY); ?>[primary_color]"
      value="<?php echo $color; ?>" placeholder="#0d6efd"
      oninput="if(/^#[0-9A-Fa-f]{6}$/.test(this.value)){this.previousElementSibling.value=this.value;var p=document.getElementById('davipay-sc-btn-preview');if(p)p.style.background=this.value;}" />
  </div>
  <p class="description">Formato: <code>#RRGGBB</code> (ej: <code>#35528C</code>). Puedes elegirlo visualmente o escribir el código.</p>
<?php }

function davipay_scs_field_font_mode()
{
  $s = davipay_scs_get_settings();
  $key = esc_attr(DAVIPAY_SCS_OPT_KEY);
  ?>
  <fieldset>
    <label style="display:block;margin:4px 0;">
      <input type="radio" name="<?php echo $key; ?>[font_mode]" value="google" <?php checked($s['font_mode'], 'google'); ?> />
      Google Fonts (selector)
    </label>

    <div style="margin:8px 0 12px; padding-left:18px;">
      <select name="<?php echo $key; ?>[google_font]">
        <?php foreach (['Poppins', 'Inter', 'Nunito', 'Roboto', 'Montserrat', 'Open Sans'] as $f): ?>
          <option value="<?php echo esc_attr($f); ?>" <?php selected($s['google_font'], $f); ?>><?php echo esc_html($f); ?>
          </option>
        <?php endforeach; ?>
      </select>
      <p class="description">Esto carga la fuente automáticamente desde Google Fonts.</p>
    </div>

    <label style="display:block;margin:4px 0;">
      <input type="radio" name="<?php echo $key; ?>[font_mode]" value="custom" <?php checked($s['font_mode'], 'custom'); ?> />
      Personalizada (tu link)
    </label>

    <div style="margin:8px 0 0; padding-left:18px;">
      <p style="margin:6px 0;">URL CSS (ej: link de Google Fonts o tu CDN):</p>
      <input type="url" class="regular-text" name="<?php echo $key; ?>[custom_font_css_url]"
        value="<?php echo esc_attr($s['custom_font_css_url']); ?>"
        placeholder="https://fonts.googleapis.com/css2?family=..." />
      <p style="margin:8px 0 6px;">Font family (ej: Poppins, Inter):</p>
      <input type="text" class="regular-text" name="<?php echo $key; ?>[custom_font_name]"
        value="<?php echo esc_attr($s['custom_font_name']); ?>" placeholder="MiFuente" />
      <p class="description">Buena práctica: pega el link oficial y el nombre exacto del font-family.</p>
    </div>
  </fieldset>
<?php }


function davipay_scs_field_currency()
{
  $s = davipay_scs_get_settings(); ?>
  <select name="<?php echo esc_attr(DAVIPAY_SCS_OPT_KEY); ?>[default_currency]">
    <option value="COP" <?php selected($s['default_currency'], 'COP'); ?>>COP</option>
    <option value="USD" <?php selected($s['default_currency'], 'USD'); ?>>USD</option>
  </select>
<?php }

function davipay_scs_field_show_currency()
{
  $s = davipay_scs_get_settings(); ?>
  <label>
    <input type="checkbox" name="<?php echo esc_attr(DAVIPAY_SCS_OPT_KEY); ?>[show_currency]" value="1" <?php checked((int) $s['show_currency'], 1); ?> />
    Mostrar selector en el formulario
  </label>
<?php }

function davipay_scs_field_limits()
{
  $s = davipay_scs_get_settings();
  $key = esc_attr(DAVIPAY_SCS_OPT_KEY);
  $trm_data = davipay_scs_get_trm_today();
  $trm = floatval(($trm_data['trm'] ?? 0) > 0 ? $trm_data['trm'] : 4000);
  ?>
  <div class="davipay-sc-limits-container" data-trm="<?php echo esc_attr($trm); ?>" style="max-width: 600px; background: #fafafa; border: 1px solid #e4e4e7; padding: 16px; border-radius: 8px;">
    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 16px; margin-bottom: 12px;">
      <div>
        <span style="font-size: 13px; font-weight: 600; color: #09090b; display: block; margin-bottom: 8px; border-bottom: 1px solid #e4e4e7; padding-bottom: 6px;">Pesos Colombianos (COP)</span>
        <div style="margin-bottom: 10px;">
          <label style="font-size: 12px; font-weight: 500; color: #71717a;">Monto Mínimo</label>
          <input type="text" class="regular-text davipay-sc-amount-input" data-currency="COP" name="<?php echo $key; ?>[cop_min]"
            value="<?php echo number_format((float)$s['cop_min'], 0, '', '.'); ?>" style="margin-top: 4px;" />
        </div>
        <div>
          <label style="font-size: 12px; font-weight: 500; color: #71717a;">Monto Máximo</label>
          <input type="text" class="regular-text davipay-sc-amount-input" data-currency="COP" name="<?php echo $key; ?>[cop_max]"
            value="<?php echo number_format((float)$s['cop_max'], 0, '', '.'); ?>" style="margin-top: 4px;" />
        </div>
      </div>
      <div>
        <span style="font-size: 13px; font-weight: 600; color: #09090b; display: block; margin-bottom: 8px; border-bottom: 1px solid #e4e4e7; padding-bottom: 6px;">Dólares Americanos (USD)</span>
        <div style="margin-bottom: 10px;">
          <label style="font-size: 12px; font-weight: 500; color: #71717a;">Monto Mínimo</label>
          <input type="text" class="regular-text davipay-sc-amount-input" data-currency="USD" name="<?php echo $key; ?>[usd_min]"
            value="<?php echo number_format((float)$s['usd_min'], 2, '.', ','); ?>" disabled style="margin-top: 4px; background: #f4f4f5; color: #71717a;" />
        </div>
        <div>
          <label style="font-size: 12px; font-weight: 500; color: #71717a;">Monto Máximo</label>
          <input type="text" class="regular-text davipay-sc-amount-input" data-currency="USD" name="<?php echo $key; ?>[usd_max]"
            value="<?php echo number_format((float)$s['usd_max'], 2, '.', ','); ?>" disabled style="margin-top: 4px; background: #f4f4f5; color: #71717a;" />
        </div>
      </div>
    </div>
    <p class="description" style="margin: 0; padding-top: 10px; border-top: 1px solid #e4e4e7; color: #71717a;">
      COP siempre editable. USD se calcula automáticamente desde COP usando la TRM del día.
    </p>
  </div>
  <script>
    (function() {
      var box = document.querySelector('.davipay-sc-limits-container');
      if (!box) return;
      var trm = parseFloat(box.getAttribute('data-trm')) || 4000;
      var copMin = box.querySelector('input[name$="[cop_min]"]');
      var copMax = box.querySelector('input[name$="[cop_max]"]');
      var usdMin = box.querySelector('input[name$="[usd_min]"]');
      var usdMax = box.querySelector('input[name$="[usd_max]"]');

      function parseCop(val) {
        var clean = String(val || '').replace(/[^0-9]/g, '');
        return clean ? parseFloat(clean) : 0;
      }

      function syncUsd(copInput, usdInput) {
        if (!copInput || !usdInput || trm <= 0) return;
        var cop = parseCop(copInput.value);
        var usd = cop / trm;
        usdInput.value = usd.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      }

      if (copMin && usdMin) {
        copMin.addEventListener('input', function() { syncUsd(copMin, usdMin); });
      }
      if (copMax && usdMax) {
        copMax.addEventListener('input', function() { syncUsd(copMax, usdMax); });
      }
    })();
  </script>
<?php }

/** Front assets (enqueue from shortcode to work with Elementor/caches) */
function davipay_scs_enqueue_front_assets()
{
  static $done = false;
  if ($done)
    return;
  $done = true;

  $s = davipay_scs_get_settings();

  // Fonts
  if ($s['font_mode'] === 'google') {
    $map = [
      'Poppins' => 'Poppins:wght@300;400;500;600;700',
      'Inter' => 'Inter:wght@300;400;500;600;700',
      'Nunito' => 'Nunito:wght@300;400;500;600;700',
      'Roboto' => 'Roboto:wght@300;400;500;700',
      'Montserrat' => 'Montserrat:wght@300;400;500;600;700',
      'Open Sans' => 'Open+Sans:wght@300;400;500;600;700',
    ];
    $gf = $s['google_font'];
    $q = $map[$gf] ?? $map['Poppins'];
    wp_enqueue_style('davipay-sc-font', 'https://fonts.googleapis.com/css2?family=' . $q . '&display=swap', [], null);
  } else {
    if (!empty($s['custom_font_css_url'])) {
      wp_enqueue_style('davipay-sc-font-custom', $s['custom_font_css_url'], [], null);
    }
  }

  wp_enqueue_style('davipay-sc', plugins_url('assets/davipay-sc.css', __FILE__), [], DAVIPAY_SCS_VERSION);

  // Davipay checkout library (load early for guest caches/optimizers)
  wp_enqueue_script('davipay-checkout-v2', 'https://checkout.epayco.co/checkout-v2.js', [], null, false);

  // Our script (keeps a fallback loader, but prefers the enqueued library)
  wp_enqueue_script('davipay-sc', plugins_url('assets/davipay-sc.js', __FILE__), ['davipay-checkout-v2'], DAVIPAY_SCS_VERSION, true);

  $trm = davipay_scs_get_trm_today();
  wp_localize_script('davipay-sc', 'DAVIPAY_SC', [
    'ajaxUrl' => admin_url('admin-ajax.php'),
    'restUrl' => rest_url('davipay/v1/session'),
    'restNonce' => wp_create_nonce('wp_rest'),
    'nonce' => wp_create_nonce('davipay_scs_nonce'),
    'mode' => $s['mode'],
    'test' => ((int) $s['test'] === 1) ? '1' : '0',
    'publicKey' => $s['davipay_public_key'],
    'defaultCurrency' => $s['default_currency'],
    'showCurrencySelector' => (int) $s['show_currency'] === 1,

    // Mobile forced standard (not configurable)
    'mobileForceStandard' => true,

    'trm' => (float) (($trm['trm'] ?? 4000) > 0 ? $trm['trm'] : 4000),
    'limits' => [
      'COP' => ['min' => (float) $s['cop_min'], 'max' => (float) $s['cop_max']],
      'USD' => ['min' => (float) $s['usd_min'], 'max' => (float) $s['usd_max']],
    ],
    'autoUsdLimits' => true,
  ]);
}

function davipay_scs_field_payment_name()
{
  $s = davipay_scs_get_settings();
  $val = $s['payment_name'] ?? 'Pago';
  $preview = strtr($val, [
    '{site_name}'  => get_bloginfo('name'),
    '{amount}'     => '50000',
    '{currency}'   => $s['default_currency'] ?? 'COP',
    '{date}'       => function_exists('wp_date') ? wp_date('Y-m-d') : date_i18n('Y-m-d'),
    '{page_title}' => 'Pagos',
  ]); ?>
  <input type="text" class="regular-text" name="<?php echo esc_attr(DAVIPAY_SCS_OPT_KEY); ?>[payment_name]"
    value="<?php echo esc_attr($val); ?>" />
  <p class="description">
    Se envía a Davipay como <code>name</code>. Variables: <code>{site_name}</code>, <code>{amount}</code>,
    <code>{currency}</code>, <code>{date}</code>, <code>{page_title}</code>.
  </p>
  <div style="margin-top:8px;padding:8px 12px;border:1px solid #e4e4e7;border-radius:6px;background:#fafafa;font-size:12px;color:#52525b;max-width:420px;">
    <strong style="color:#09090b;">Vista previa:</strong> <?php echo esc_html($preview); ?>
  </div>
<?php }

function davipay_scs_field_payment_description()
{
  $s = davipay_scs_get_settings();
  $preview = davipay_scs_render_payment_description($s, '50000', $s['default_currency'] ?? 'COP', 'Pagos'); ?>
  <input type="text" class="regular-text" name="<?php echo esc_attr(DAVIPAY_SCS_OPT_KEY); ?>[payment_description]"
    value="<?php echo esc_attr($s['payment_description'] ?? 'Pago en {site_name}'); ?>" />
  <p class="description">
    Se envía a Davipay como <code>description</code>. Variables: <code>{site_name}</code>, <code>{amount}</code>,
    <code>{currency}</code>, <code>{date}</code>, <code>{page_title}</code>.
  </p>
  <div style="margin-top:8px;padding:8px 12px;border:1px solid #e4e4e7;border-radius:6px;background:#fafafa;font-size:12px;color:#52525b;max-width:420px;">
    <strong style="color:#09090b;">Vista previa:</strong> <?php echo esc_html($preview); ?>
  </div>
<?php }

function davipay_scs_field_url_response()
{
  $s = davipay_scs_get_settings(); ?>
  <input type="url" class="regular-text" name="<?php echo esc_attr(DAVIPAY_SCS_OPT_KEY); ?>[url_response]"
    value="<?php echo esc_attr($s['url_response'] ?? ''); ?>" placeholder="https://..." />
  <p class="description">
    Opcional. URL a la que se redirige al usuario después del pago. <br>
    Si se deja vacío, se usará la misma página donde está el botón.
  </p>
<?php }

function davipay_scs_field_methods_disable()
{
  $s = davipay_scs_get_settings();
  $disabled = is_array($s['methods_disable'] ?? null) ? $s['methods_disable'] : [];
  $groups = [
    [
      'label' => 'Tarjeta de crédito y/o débito (TDC)',
      'code'  => 'TDC',
      'items' => [
        'TDCN'  => 'Tarjeta de crédito (TDCN)',
        '3DS'   => 'Tarjeta de crédito 3DS (3DS)',
        '3DSVS' => '3DS Visa (3DSVS)',
        '3DSMC' => '3DS Mastercard (3DSMC)',
        'OCP'   => 'One click payment (OCP)',
        'FMF'   => 'Tarjeta Mefía (FMF)',
      ],
    ],
    [
      'label' => 'Cuentas de ahorro y/o corriente (ACH)',
      'code'  => 'ACH',
      'items' => [
        'PSE' => 'PSE (PSE)',
        'CAH' => 'Cuentas de ahorro (CAH)',
        'BBC' => 'Botón Bancolombia (BBC)',
      ],
    ],
    [
      'label' => 'Efectivo (CASH)',
      'code'  => 'CASH',
      'items' => [
        'RRF'    => 'Recaudo Referenciado (RRF)',
        'CCO'    => 'Pagos Presenciales (CCO)',
        'OTHERS' => 'Pagos presenciales: Oficinas y Corresponsales (OTHERS)',
      ],
    ],
    [
      'label' => 'Billeteras Digitales (WLL)',
      'code'  => 'WLL',
      'items' => [
        'DP'   => 'Daviplata (DP)',
        'GPAY' => 'Google Pay (GPAY)',
        'APP'  => 'Apple Pay (APP)',
        'CTP'  => 'Click to Pay (CTP)',
      ],
    ],
    [
      'label' => 'Puntos / Bonos redimibles',
      'code'  => '',
      'items' => [
        'MPD' => 'Puntos y Crédito Davivienda (MPD)',
        'PCO' => 'Puntos Colombia (PCO)',
      ],
    ],
    [
      'label' => 'Métodos internacionales (MI)',
      'code'  => 'MI',
      'items' => [
        'PP' => 'PayPal (PP)',
        'SP' => 'SafetyPay (SP)',
      ],
    ],
    [
      'label' => 'Productos Davivienda y Otros',
      'code'  => '',
      'items' => [
        'PDD'    => 'Tarjetas de crédito y/o Davipuntos (PDD)',
        'CAPD'   => 'CAPD (CAPD)',
        'CRYP'   => 'Criptomonedas (CRYP)',
        'MPM'    => 'Múltiples Medios de Pago 2TC (MPM)',
        'CDV'    => 'Cuentas Davivienda (CDV)',
      ],
    ],
  ];

  foreach ($groups as $group) : ?>
    <div data-davipay-group="1" style="margin-bottom:12px;">
      <?php if (!empty($group['code'])) : ?>
        <label style="display:block;font-weight:600;margin-bottom:4px;">
          <input type="checkbox"
            data-davipay-cat="1"
            name="<?php echo esc_attr(DAVIPAY_SCS_OPT_KEY); ?>[methods_disable][]"
            value="<?php echo esc_attr($group['code']); ?>"
            <?php checked(in_array($group['code'], $disabled, true)); ?> />
          <?php echo esc_html($group['label']); ?>
        </label>
      <?php else : ?>
        <strong style="display:block;margin-bottom:4px;"><?php echo esc_html($group['label']); ?></strong>
      <?php endif; ?>

      <?php if (!empty($group['items'])) : ?>
        <div style="<?php echo !empty($group['code']) ? 'margin-left:20px;' : ''; ?>">
          <?php foreach ($group['items'] as $code => $label) : ?>
            <label style="display:inline-block;margin-right:14px;margin-bottom:4px;">
              <input type="checkbox"
                data-davipay-child="1"
                name="<?php echo esc_attr(DAVIPAY_SCS_OPT_KEY); ?>[methods_disable][]"
                value="<?php echo esc_attr($code); ?>"
                <?php checked(in_array($code, $disabled, true)); ?> />
              <?php echo esc_html($label); ?>
            </label>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
  <script>
    (function() {
      document.querySelectorAll('[data-davipay-group="1"]').forEach(function(group) {
        var cat = group.querySelector('[data-davipay-cat="1"]');
        var children = group.querySelectorAll('[data-davipay-child="1"]');
        if (!cat || !children.length) return;

        function syncChildren(checked) {
          children.forEach(function(ch) { ch.checked = checked; });
        }

        if (cat.checked) {
          syncChildren(true);
        }

        cat.addEventListener('change', function() {
          syncChildren(cat.checked);
        });

        children.forEach(function(ch) {
          ch.addEventListener('change', function() {
            if (!ch.checked) {
              cat.checked = false;
            } else {
              var allChecked = Array.prototype.every.call(children, function(c) { return c.checked; });
              if (allChecked) cat.checked = true;
            }
          });
        });
      });
    })();
  </script>
  <p class="description">
    Opcional. Marca las categorías o medios de pago específicos que deseas ocultar en el checkout (se envía como <code>methodsDisable</code> a Davipay).
  </p>
<?php }

function davipay_scs_field_auto_usd_limits_forced()
{
  $trm = davipay_scs_get_trm_today();
  $trmText = number_format(floatval(($trm['trm'] ?? 0) > 0 ? $trm['trm'] : 4000), 2, ',', '.');
  ?>
  <div class="davipay-sc-inline" style="margin-top:4px;">
    <span class="davipay-sc-pill davipay-sc-badge-ok">Siempre automático</span>
    <span class="davipay-sc-admin-small">USD se calcula desde COP usando la TRM del día
      (<?php echo esc_html($trmText); ?>).</span>
  </div>
  <p class="description" style="margin-top:8px;">COP siempre editable. USD queda bloqueado y solo se muestra como
    referencia.</p>
<?php }



/** Shortcode markup */
add_shortcode('davipay_smart_checkout', function ($atts = []) {
  $atts = shortcode_atts([
    'amount'      => '',
    'currency'    => '',
    'description' => '',
  ], $atts, 'davipay_smart_checkout');
  davipay_scs_enqueue_front_assets();
  $s = davipay_scs_get_settings();

  $fontName = ($s['font_mode'] === 'google') ? $s['google_font'] : ($s['custom_font_name'] ?: 'Poppins');
  $vars = sprintf(
    '--davipay-sc-primary:%s;--davipay-sc-font:%s;',
    esc_attr($s['primary_color']),
    esc_attr("'" . $fontName . "', system-ui, -apple-system, Segoe UI, Roboto, Arial, sans-serif")
  );

  ob_start(); ?>
  <div class="davipay-sc-wrap" style="<?php echo $vars; ?>">
    <form class="davipay-sc-form" data-davipay-sc="1" method="post" action="" novalidate>
      <div class="davipay-sc-center">

        <div class="davipay-sc-row">
          <label class="davipay-sc-label">Monto</label>
          <input type="text" class="davipay-sc-control" name="amount" placeholder="Monto" inputmode="decimal"
            autocomplete="off" pattern="^[0-9.,]+$" required>
          <div class="davipay-sc-range-hint"></div>
        </div>

        <?php if ((int) $s['show_currency'] === 1): ?>
          <div class="davipay-sc-row">
            <label class="davipay-sc-label">Divisa</label>
            <select class="davipay-sc-control" name="currency" required>
              <option value="COP" <?php selected($s['default_currency'], 'COP'); ?>>COP</option>
              <option value="USD" <?php selected($s['default_currency'], 'USD'); ?>>USD</option>
            </select>
          </div>
        <?php else: ?>
          <input type="hidden" name="currency" value="<?php echo esc_attr($s['default_currency']); ?>">
        <?php endif; ?>

        <?php
        $btn_style = $s['button_style'] ?? 'simple';
        $img_options = davipay_scs_button_image_options();
        if ($btn_style !== 'simple' && isset($img_options[$btn_style])): ?>
          <button type="button" class="davipay-sc-btn davipay-sc-btn-svg" data-davipay-sc-pay="1"
            style="background:transparent !important;border:0 !important;padding:0 !important;cursor:pointer;box-shadow:none !important;border-radius:0 !important;width:auto !important;">
            <img src="<?php echo esc_url($img_options[$btn_style]); ?>" alt="<?php echo esc_attr($s['button_text']); ?>" style="width:260px;max-width:100%;height:auto;display:block;" />
          </button>
        <?php else: ?>
          <button type="button" class="davipay-sc-btn"
            data-davipay-sc-pay="1"><?php echo esc_html($s['button_text']); ?></button>
        <?php endif; ?>
        <div class="davipay-sc-msg" aria-live="polite"></div>

      </div>
    </form>
  </div>
  <?php
  return ob_get_clean();
});

/** Confirmation webhook receiver: /?davipay_confirmation=1 */
add_action('init', function () {
  if (!isset($_GET['davipay_confirmation'])) {
    return;
  }

  $ref = isset($_REQUEST['x_ref_payco']) ? sanitize_text_field(wp_unslash($_REQUEST['x_ref_payco'])) : '';
  if ($ref === '') {
    wp_send_json_error(['message' => 'Missing x_ref_payco'], 400);
  }

  $tx_list = get_option('davipay_scs_transactions', []);
  if (!is_array($tx_list)) {
    $tx_list = [];
  }

  $tx_list[$ref] = [
    'ref'      => $ref,
    'code'     => isset($_REQUEST['x_cod_response']) ? (int) $_REQUEST['x_cod_response'] : 0,
    'status'   => isset($_REQUEST['x_response']) ? sanitize_text_field(wp_unslash($_REQUEST['x_response'])) : 'Desconocido',
    'amount'   => isset($_REQUEST['x_amount']) ? sanitize_text_field(wp_unslash($_REQUEST['x_amount'])) : '',
    'currency' => isset($_REQUEST['x_currency_code']) ? sanitize_text_field(wp_unslash($_REQUEST['x_currency_code'])) : 'COP',
    'method'   => isset($_REQUEST['x_franchise']) ? sanitize_text_field(wp_unslash($_REQUEST['x_franchise'])) : 'Davipay',
    'date'     => isset($_REQUEST['x_transaction_date']) ? sanitize_text_field(wp_unslash($_REQUEST['x_transaction_date'])) : current_time('mysql'),
  ];

  if (count($tx_list) > 50) {
    $tx_list = array_slice($tx_list, -50, null, true);
  }

  update_option('davipay_scs_transactions', array_reverse($tx_list, true), false);
  wp_send_json_success(['received' => true]);
});

/** Clean URL support for response page: /<slug>/<ref_payco> */
add_filter('query_vars', function ($vars) {
  $vars[] = 'ref_payco';
  return $vars;
});

add_action('init', function () {
  $s = davipay_scs_get_settings();
  $url = trim((string) ($s['url_response'] ?? ''));
  $path = $url ? trim((string) wp_parse_url($url, PHP_URL_PATH), '/') : 'resultado-transaccion';
  if ($path !== '') {
    add_rewrite_rule('^' . preg_quote($path, '/') . '/([^/]+)/?$', 'index.php?pagename=' . $path . '&ref_payco=$matches[1]', 'top');
    if (get_option('davipay_scs_rewrite_ver') !== DAVIPAY_SCS_VERSION) {
      flush_rewrite_rules(false);
      update_option('davipay_scs_rewrite_ver', DAVIPAY_SCS_VERSION, false);
    }
  }
});

add_action('template_redirect', function () {
  if (isset($_GET['ref_payco']) && $_GET['ref_payco'] !== '') {
    $s = davipay_scs_get_settings();
    $url = trim((string) ($s['url_response'] ?? ''));
    $path = $url ? trim((string) wp_parse_url($url, PHP_URL_PATH), '/') : 'resultado-transaccion';
    if ($path !== '' && is_page($path)) {
      $ref = sanitize_text_field(wp_unslash($_GET['ref_payco']));
      wp_safe_redirect(home_url('/' . $path . '/' . rawurlencode($ref) . '/'));
      exit;
    }
  }
});

/**
 * Response / Confirmation page widget shortcode: [davipay_response]
 * Shares the same typography and front-end CSS variables as [davipay_smart_checkout].
 */
add_shortcode('davipay_response', function () {
  davipay_scs_enqueue_front_assets();
  $s = davipay_scs_get_settings();

  $font_family = ($s['font_mode'] === 'google')
    ? "'" . $s['google_font'] . "', system-ui, -apple-system, Segoe UI, Roboto, Arial, sans-serif"
    : (!empty($s['custom_font_family']) ? $s['custom_font_family'] : "system-ui, -apple-system, Segoe UI, Roboto, Arial, sans-serif");

  $ref = isset($_GET['ref_payco']) ? sanitize_text_field(wp_unslash($_GET['ref_payco'])) : sanitize_text_field((string) get_query_var('ref_payco', ''));

  ob_start();
  ?>
  <div class="davipay-sc-wrap" style="--davipay-font: <?php echo esc_attr($font_family); ?>; --davipay-primary: <?php echo esc_attr($s['primary_color']); ?>;">
    <div class="davipay-sc-card davipay-sc-receipt" style="max-width:640px;width:100%;box-sizing:border-box;margin:0 auto;padding:28px;border:1px solid #e4e4e7;border-radius:12px;background:#fff;box-shadow:0 4px 16px rgba(0,0,0,0.04);font-family:var(--davipay-font);">
      <?php if (!$ref): ?>
        <p style="margin:0;color:#71717a;font-size:14px;text-align:center;">No se encontró referencia de pago (<code>ref_payco</code>) en la URL.</p>
      <?php else:
        $data = [];
        if (is_numeric($ref) && !empty($s['davipay_public_key']) && !empty($s['davipay_private_key'])) {
          $gw = new Davipay_SCS_Gateway();
          $tk = $gw->get_token($s['davipay_public_key'], $s['davipay_private_key']);
          $d  = !is_wp_error($tk) ? $gw->get_transaction_detail($tk, $ref) : [];
          if (!empty($d)) {
            $st = $d['status'] ?? ($d['response'] ?? 'Desconocido');
            $data = [
              'x_ref_payco'            => $d['referencePayco'] ?? $ref,
              'x_amount'               => $d['amount'] ?? '',
              'x_currency_code'        => $d['currency'] ?? 'COP',
              'x_description'          => $d['description'] ?? '',
              'x_franchise'            => $d['paymentMethod'] ?? ($d['franchise'] ?? ''),
              'x_transaction_date'     => $d['transactionDate'] ?? '',
              'x_response'             => $st,
              'x_cod_response'         => stripos((string) $st, 'acept') !== false ? 1 : (stripos((string) $st, 'pend') !== false ? 3 : 2),
              'x_response_reason_text' => $d['response'] ?? '',
            ];
          }
        } else {
          $res = wp_remote_get('https://secure.epayco.co/validation/v1/reference/' . rawurlencode($ref), ['timeout' => 15]);
          if (!is_wp_error($res) && wp_remote_retrieve_response_code($res) === 200) {
            $json = json_decode(wp_remote_retrieve_body($res), true);
            $data = $json['data'] ?? [];
          }
        }
        $status = $data['x_response'] ?? 'Desconocido';
        $code   = (int) ($data['x_cod_response'] ?? 0);
        $badge_bg = $code === 1 ? '#ecfdf5' : ($code === 3 ? '#fffbeb' : '#fef2f2');
        $badge_fg = $code === 1 ? '#065f46' : ($code === 3 ? '#92400e' : '#991b1b');
        $status_icon = $code === 1
          ? '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><path d="m9 11 3 3L22 4"/></svg>'
          : ($code === 3
            ? '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>'
            : '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m15 9-6 6"/><path d="m9 9 6 6"/></svg>');
      ?>
        <div style="display:flex;align-items:center;justify-content:space-between;padding-bottom:16px;margin-bottom:16px;border-bottom:1px solid #f4f4f5;">
          <strong style="font-size:17px;font-weight:600;color:#09090b;">Resumen de tu transacción</strong>
          <span style="display:inline-flex;align-items:center;gap:6px;padding:5px 12px;border-radius:999px;font-size:12px;font-weight:600;background:<?php echo esc_attr($badge_bg); ?>;color:<?php echo esc_attr($badge_fg); ?>;">
            <?php echo $status_icon . esc_html($status); ?>
          </span>
        </div>
        <?php if (!empty($data['x_ref_payco']) || !empty($data['x_cod_response'])):
          $cur = strtoupper((string) ($data['x_currency_code'] ?? 'COP'));
          $amt = isset($data['x_amount']) ? '$' . number_format((float) $data['x_amount'], $cur === 'USD' ? 2 : 0, ',', '.') . ' ' . $cur : '';
          $raw_date = $data['x_transaction_date'] ?? '';
          $fmt_date = $raw_date;
          if ($raw_date) {
            try {
              $dt = new DateTime($raw_date);
              $days = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
              $months = ['', 'ENE', 'FEB', 'MAR', 'ABR', 'MAY', 'JUN', 'JUL', 'AGO', 'SEP', 'OCT', 'NOV', 'DIC'];
              $ampm = $dt->format('A') === 'AM' ? 'A.M.' : 'P.M.';
              $fmt_date = $days[(int) $dt->format('w')] . ' ' . $dt->format('d') . '/' . $months[(int) $dt->format('n')] . '/' . $dt->format('Y') . ' - ' . $dt->format('h:i:s') . ' ' . $ampm;
            } catch (Exception $e) {
              $fmt_date = $raw_date;
            }
          }
          $rows = [
            ['Monto', $amt, '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#71717a" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="20" height="12" x="2" y="6" rx="2"/><circle cx="12" cy="12" r="2"/><path d="M6 12h.01M18 12h.01"/></svg>'],
          ];
          if (!empty($data['x_response_reason_text'])) {
            $reason = trim((string) $data['x_response_reason_text']);
            if (function_exists('mb_substr') && function_exists('mb_strtolower') && function_exists('mb_strtoupper')) {
              $reason = mb_strtoupper(mb_substr($reason, 0, 1, 'UTF-8'), 'UTF-8') . mb_strtolower(mb_substr($reason, 1, null, 'UTF-8'), 'UTF-8');
            }
            $brands = ['Gana', 'Efecty', 'Daviplata', 'PSE', 'Baloto', 'Sured', 'Punto Red', 'Red Servi', 'Bancolombia', 'Davivienda', 'PayPal', 'SafetyPay'];
            foreach ($brands as $brand) {
              $reason = preg_replace('/\b' . preg_quote($brand, '/') . '\b/iu', $brand, $reason);
            }
            $rows[] = ['Detalle', $reason, '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#71717a" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>'];
          }
          $rows[] = ['Referencia', $data['x_ref_payco'] ?? $ref, '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#71717a" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="4" x2="20" y1="9" y2="9"/><line x1="4" x2="20" y1="15" y2="15"/><line x1="10" x2="8" y1="3" y2="21"/><line x1="16" x2="14" y1="3" y2="21"/></svg>'];
          $rows[] = ['Descripción', $data['x_description'] ?? '', '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#71717a" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/></svg>'];
          function davipay_scs_format_payment_method($code)
{
  $key = strtoupper(trim((string) $code));
  static $map = [
    'AM'      => 'American Express',
    'APP'     => 'Apple Pay',
    'BA'      => 'Baloto',
    'BBC'     => 'Botón Bancolombia',
    'BRE-VNP' => 'Bre-b venta no presente',
    'BRE-VP'  => 'Bre-b venta presente',
    'CB'      => 'Credibanco Botón',
    'CDV'     => 'Cuentas Davivienda',
    'COD'     => 'Codensa',
    'CR'      => 'Crédito Credencial',
    'CTP'     => 'Click to Pay',
    'DAI'     => 'Débito Automático Interbancario',
    'DC'      => 'Diners Club',
    'DM'      => 'Débito Mastercard',
    'DP'      => 'Daviplata',
    'DPA'     => 'Daviplata App',
    'DV'      => 'Débito Visa',
    'EF'      => 'Efecty',
    'EPM'     => 'Epm',
    'FMF'     => 'Tarjeta Mefía',
    'GA'      => 'Gana',
    'GPAY'    => 'Google Pay',
    'MC'      => 'Crédito Mastercard',
    'MPD'     => 'Puntos y Crédito Davivienda',
    'MPM'     => 'Múltiples Medios de Pago (2TC)',
    'OSP'     => 'Master PCO transactions',
    'PCO'     => 'Puntos Colombia',
    'POS'     => 'Venta Presente',
    'POS-AM'  => 'Venta Presente American Express',
    'POS-DC'  => 'Venta Presente Diners Club',
    'POS-MC'  => 'Venta Presente MasterCard',
    'POS-VS'  => 'Venta Presente Visa',
    'PP'      => 'PayPal',
    'PR'      => 'Punto Red',
    'PSE'     => 'PSE',
    'QR'      => 'Código QR',
    'RDP'     => 'Recarga Daviplata PSE',
    'RRF'     => 'Recaudo Referenciado',
    'RS'      => 'Red Servi',
    'SP'      => 'SafetyPay',
    'SPF'     => 'Split Payment',
    'SR'      => 'Sured',
    'SRF'     => 'Split Receiver Fee',
    'T2P'     => 'Tap To Phone',
    'TC-PSE'  => 'Pago combinado TC + PSE',
    'VS'      => 'Crédito Visa',
  ];
  return $map[$key] ?? (string) $code;
}

if (!empty($data['x_franchise']) && strtoupper((string) $data['x_franchise']) !== 'N/A') {
            $rows[] = ['Método', davipay_scs_format_payment_method($data['x_franchise']), '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#71717a" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="20" height="14" x="2" y="5" rx="2"/><line x1="2" x2="22" y1="10" y2="10"/></svg>'];
          }
          $rows[] = ['Fecha', $fmt_date, '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#71717a" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="18" height="18" x="3" y="4" rx="2"/><line x1="16" x2="16" y1="2" y2="6"/><line x1="8" x2="8" y1="2" y2="6"/><line x1="3" x2="21" y1="10" y2="10"/></svg>'];
        ?>
          <div style="display:flex;flex-direction:column;gap:10px;font-size:13px;">
            <?php foreach ($rows as $row): ?>
              <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;padding:6px 0;border-bottom:1px dashed #f4f4f5;">
                <span style="display:inline-flex;align-items:center;gap:8px;color:#71717a;"><?php echo $row[2] . esc_html($row[0]); ?></span>
                <strong style="color:#09090b;font-weight:500;text-align:right;"><?php echo esc_html($row[1]); ?></strong>
              </div>
            <?php endforeach; ?>
          </div>
          <div class="davipay-sc-no-print" style="margin-top:18px;padding-top:14px;border-top:1px solid #f4f4f5;display:flex;justify-content:flex-end;">
            <button type="button" onclick="window.print();" style="display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border:1px solid #e4e4e7;border-radius:6px;background:#fff;color:#09090b;font-size:12px;font-weight:500;cursor:pointer;">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect width="12" height="8" x="6" y="14"/></svg>
              Imprimir / Guardar PDF
            </button>
          </div>
          <style>@media print{body *{visibility:hidden !important;}.davipay-sc-receipt,.davipay-sc-receipt *{visibility:visible !important;}.davipay-sc-receipt{position:fixed !important;left:50% !important;top:24px !important;transform:translateX(-50%) !important;box-shadow:none !important;}.davipay-sc-no-print{display:none !important;}}</style>
        <?php else: ?>
          <p style="margin:0;color:#71717a;font-size:13px;">No pudimos consultar el detalle de la referencia <code><?php echo esc_html($ref); ?></code> en este momento.</p>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
  <?php
  return ob_get_clean();
});

/** Confirmation webhook receiver: /?davipay_confirmation=1 */
add_action('init', function () {
  if (!isset($_GET['davipay_confirmation'])) {
    return;
  }

  $ref = isset($_REQUEST['x_ref_payco']) ? sanitize_text_field(wp_unslash($_REQUEST['x_ref_payco'])) : '';
  if ($ref === '') {
    wp_send_json_error(['message' => 'Missing x_ref_payco'], 400);
  }

  $tx_list = get_option('davipay_scs_transactions', []);
  if (!is_array($tx_list)) {
    $tx_list = [];
  }

  $tx_list[$ref] = [
    'ref'      => $ref,
    'code'     => isset($_REQUEST['x_cod_response']) ? (int) $_REQUEST['x_cod_response'] : 0,
    'status'   => isset($_REQUEST['x_response']) ? sanitize_text_field(wp_unslash($_REQUEST['x_response'])) : 'Desconocido',
    'amount'   => isset($_REQUEST['x_amount']) ? sanitize_text_field(wp_unslash($_REQUEST['x_amount'])) : '',
    'currency' => isset($_REQUEST['x_currency_code']) ? sanitize_text_field(wp_unslash($_REQUEST['x_currency_code'])) : 'COP',
    'method'   => isset($_REQUEST['x_franchise']) ? sanitize_text_field(wp_unslash($_REQUEST['x_franchise'])) : 'Davipay',
    'date'     => isset($_REQUEST['x_transaction_date']) ? sanitize_text_field(wp_unslash($_REQUEST['x_transaction_date'])) : current_time('mysql'),
  ];

  if (count($tx_list) > 50) {
    $tx_list = array_slice($tx_list, -50, null, true);
  }

  update_option('davipay_scs_transactions', array_reverse($tx_list, true), false);
  wp_send_json_success(['received' => true]);
});

/** Clean URL support for response page: /<slug>/<ref_payco> */
add_filter('query_vars', function ($vars) {
  $vars[] = 'ref_payco';
  return $vars;
});

add_action('init', function () {
  $s = davipay_scs_get_settings();
  $url = trim((string) ($s['url_response'] ?? ''));
  $path = $url ? trim((string) wp_parse_url($url, PHP_URL_PATH), '/') : 'resultado-transaccion';
  if ($path !== '') {
    add_rewrite_rule('^' . preg_quote($path, '/') . '/([^/]+)/?$', 'index.php?pagename=' . $path . '&ref_payco=$matches[1]', 'top');
    if (get_option('davipay_scs_rewrite_ver') !== DAVIPAY_SCS_VERSION) {
      flush_rewrite_rules(false);
      update_option('davipay_scs_rewrite_ver', DAVIPAY_SCS_VERSION, false);
    }
  }
});

add_action('template_redirect', function () {
  if (isset($_GET['ref_payco']) && $_GET['ref_payco'] !== '') {
    $s = davipay_scs_get_settings();
    $url = trim((string) ($s['url_response'] ?? ''));
    $path = $url ? trim((string) wp_parse_url($url, PHP_URL_PATH), '/') : 'resultado-transaccion';
    if ($path !== '' && is_page($path)) {
      $ref = sanitize_text_field(wp_unslash($_GET['ref_payco']));
      wp_safe_redirect(home_url('/' . $path . '/' . rawurlencode($ref) . '/'));
      exit;
    }
  }
});


/** Render description template */
function davipay_scs_render_payment_description($settings, $amount, $currency, $page_title = '')
{
  $tpl = isset($settings['payment_description']) && $settings['payment_description'] !== '' ? (string) $settings['payment_description'] : 'Pago en {site_name}';
  $repl = [
    '{site_name}' => get_bloginfo('name'),
    '{amount}' => (string) $amount,
    '{currency}' => (string) $currency,
    '{date}' => function_exists('wp_date') ? wp_date('Y-m-d') : date_i18n('Y-m-d'),
    '{page_title}' => (string) $page_title,
  ];
  return strtr($tpl, $repl);
}

/** Helper: Apify token */
// Payment gateway & AJAX endpoints are handled by Davipay_SCS_Ajax_Handler in includes/.
