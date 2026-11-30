<?php

if (!defined('ABSPATH')) {
  exit;
}

/**
 * Handles front-end and admin AJAX endpoints.
 */
class Davipay_SCS_Ajax_Handler
{
  /** @var Davipay_SCS_Payment_Gateway_Interface */
  private $gateway;

  public function __construct(Davipay_SCS_Payment_Gateway_Interface $gateway)
  {
    $this->gateway = $gateway;
  }

  public function register()
  {
    add_action('wp_ajax_nopriv_davipay_create_session', [$this, 'create_session']);
    add_action('wp_ajax_davipay_create_session', [$this, 'create_session']);
    add_action('wp_ajax_davipay_refresh_trm', [$this, 'refresh_trm']);
    add_action('rest_api_init', [$this, 'register_rest_routes']);
  }

  public function register_rest_routes()
  {
    register_rest_route('davipay/v1', '/session', [
      'methods'             => 'POST',
      'callback'            => [$this, 'create_session'],
      'permission_callback' => '__return_true',
    ]);
  }

  public function create_session()
  {
    $nonce = isset($_POST['nonce']) ? sanitize_text_field($_POST['nonce']) : '';
    if (!wp_verify_nonce($nonce, 'davipay_scs_nonce')) {
      wp_send_json_error(['message' => 'Nonce inválido o expirado. Recarga la página e intenta de nuevo.'], 403);
    }

    $post_amount = isset($_POST['amount']) ? str_replace(',', '.', sanitize_text_field($_POST['amount'])) : '0';
    $clean_amount_str = preg_replace('/[^0-9.]/', '', $post_amount);
    $amount = floatval($clean_amount_str);
    $currency = isset($_POST['currency']) ? strtoupper(sanitize_text_field($_POST['currency'])) : 'COP';
    if (!in_array($currency, ['COP', 'USD'], true)) {
      $currency = 'COP';
    }

    if ($amount <= 0) {
      wp_send_json_error(['message' => 'Monto inválido'], 400);
    }

    $s = davipay_scs_get_settings();

    $min = $currency === 'USD' ? (float) ($s['usd_min'] ?? 1) : (float) ($s['cop_min'] ?? 5000);
    $max = $currency === 'USD' ? (float) ($s['usd_max'] ?? 999999) : (float) ($s['cop_max'] ?? 5000000);
    if ($min > 0 && $amount < $min) {
      wp_send_json_error(['message' => 'El monto mínimo por transacción es ' . number_format($min, $currency === 'USD' ? 2 : 0) . ' ' . $currency . '.'], 400);
    }
    if ($max > 0 && $amount > $max) {
      wp_send_json_error(['message' => 'El monto máximo por transacción es ' . number_format($max, $currency === 'USD' ? 2 : 0) . ' ' . $currency . '.'], 400);
    }

    $public  = $s['davipay_public_key'] ?? '';
    $private = $s['davipay_private_key'] ?? '';
    if (!$public || !$private) {
      wp_send_json_error(['message' => 'Faltan credenciales Davipay. Ve a Settings → Davipay Smart Checkout y configúralas.'], 500);
    }

    $token = $this->gateway->get_token($public, $private);
    if (is_wp_error($token)) {
      wp_send_json_error(['message' => $token->get_error_message()], 400);
    }

    $payload = [
      'checkout_version' => '2',
      'name'             => !empty($s['payment_name']) ? $s['payment_name'] : 'Pago',
      'description'      => davipay_scs_render_payment_description($s, $amount, $currency, isset($_POST['page_title']) ? sanitize_text_field($_POST['page_title']) : ''),
      'currency'         => $currency,
      'amount'           => $amount,
      'response'         => !empty($s['url_response']) ? $s['url_response'] : (isset($_POST['url_response']) ? esc_url_raw($_POST['url_response']) : home_url()),
      'confirmation'     => home_url('/?davipay_confirmation=1'),
      'test'             => (string) $s['test'] === '1',
    ];

    if (!empty($s['methods_disable']) && is_array($s['methods_disable'])) {
      $payload['methodsDisable'] = array_values($s['methods_disable']);
    }

    $session_id = $this->gateway->create_session($token, $payload);
    if (is_wp_error($session_id)) {
      wp_send_json_error(['message' => $session_id->get_error_message()], 400);
    }

    wp_send_json_success(['sessionId' => $session_id]);
  }

  public function refresh_trm()
  {
    if (!current_user_can('manage_options')) {
      wp_send_json_error(['message' => 'No autorizado'], 403);
    }

    delete_transient(DAVIPAY_SCS_TRM_TRANSIENT);
    $trm = davipay_scs_get_trm_today();

    wp_send_json_success([
      'trm'           => $trm['trm'],
      'vigenciadesde' => $trm['vigenciadesde'],
      'fetched_at'    => $trm['fetched_at'],
    ]);
  }
}
