<?php

if (!defined('ABSPATH')) {
  exit;
}

/**
 * Davipay Apify v2 gateway implementation.
 */
class Davipay_SCS_Gateway implements Davipay_SCS_Payment_Gateway_Interface
{
  /** @var string */
  private $base_url;

  public function __construct($base_url = 'https://apify.epayco.co')
  {
    $this->base_url = rtrim($base_url, '/');
  }

  public function get_token($public, $private)
  {
    $basic = base64_encode($public . ':' . $private);

    $res = wp_remote_post($this->base_url . '/login', [
      'headers' => [
        'Content-Type'  => 'application/json',
        'Authorization' => 'Basic ' . $basic,
      ],
      'timeout' => 20,
    ]);

    if (is_wp_error($res)) {
      return $res;
    }

    $code = wp_remote_retrieve_response_code($res);
    $body = wp_remote_retrieve_body($res);

    if ($code < 200 || $code >= 300) {
      return new WP_Error('davipay_login_failed', $body ?: 'Login failed');
    }

    $json = json_decode($body, true);
    $token = $json['token'] ?? ($json['data']['token'] ?? null);
    if (!$token) {
      return new WP_Error('davipay_no_token', 'No token returned');
    }

    return $token;
  }

  public function create_session($token, array $payload)
  {
    $res = wp_remote_post($this->base_url . '/payment/session/create', [
      'headers' => [
        'Content-Type'  => 'application/json',
        'Authorization' => 'Bearer ' . $token,
      ],
      'body'    => wp_json_encode($payload),
      'timeout' => 20,
    ]);

    if (is_wp_error($res)) {
      return $res;
    }

    $code = wp_remote_retrieve_response_code($res);
    $body = wp_remote_retrieve_body($res);

    if ($code < 200 || $code >= 300) {
      return new WP_Error('davipay_session_failed', $body ?: 'Session create failed');
    }

    $json = json_decode($body, true);
    $session_id = $json['data']['sessionId'] ?? null;
    if (!$session_id) {
      $detail = $json['textResponse'] ?? $json['message'] ?? $json['data']['error'] ?? $body;
      $msg = 'No sessionId returned: ' . (is_string($detail) ? $detail : wp_json_encode($detail));
      if (!empty($json['data'])) {
        $msg .= ' | ' . wp_json_encode($json['data']);
      }
      return new WP_Error('davipay_no_session', $msg);
    }

    return $session_id;
  }

  public function get_transactions($token, $limit = 15)
  {
    $res = wp_remote_post($this->base_url . '/transaction', [
      'headers' => [
        'Content-Type'  => 'application/json',
        'Authorization' => 'Bearer ' . $token,
      ],
      'body'    => wp_json_encode(['pagination' => ['page' => 1, 'limit' => (int) $limit]]),
      'timeout' => 15,
    ]);

    if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) {
      return [];
    }

    $json = json_decode(wp_remote_retrieve_body($res), true);
    $rows = $json['data']['data'] ?? ($json['data'] ?? []);
    return is_array($rows) ? $rows : [];
  }

  public function get_transaction_detail($token, $reference_payco)
  {
    $res = wp_remote_post($this->base_url . '/transaction/detail', [
      'headers' => [
        'Content-Type'  => 'application/json',
        'Authorization' => 'Bearer ' . $token,
      ],
      'body'    => wp_json_encode(['referencePayco' => (int) $reference_payco]),
      'timeout' => 15,
    ]);

    if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) {
      return [];
    }

    $json = json_decode(wp_remote_retrieve_body($res), true);
    return is_array($json['data'] ?? null) ? $json['data'] : [];
  }
}
