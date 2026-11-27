<?php

if (!defined('ABSPATH')) {
  exit;
}

/**
 * Contract for payment gateway clients (Dependency Inversion).
 */
interface Davipay_SCS_Payment_Gateway_Interface
{
  /**
   * Authenticate with the gateway and return a bearer token.
   *
   * @param string $public
   * @param string $private
   * @return string|WP_Error
   */
  public function get_token($public, $private);

  /**
   * Create a checkout session and return the sessionId.
   *
   * @param string $token
   * @param array  $payload
   * @return string|WP_Error
   */
  public function create_session($token, array $payload);
}
