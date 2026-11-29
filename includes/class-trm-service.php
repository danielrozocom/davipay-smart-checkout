<?php

if (!defined('ABSPATH')) {
  exit;
}

/**
 * Fetches and caches the daily COP/USD TRM exchange rate.
 */
class Davipay_SCS_TRM_Service
{
  /** @var string */
  private $transient_key;

  public function __construct($transient_key = 'davipay_scs_trm_today')
  {
    $this->transient_key = $transient_key;
  }

  public function fetch_remote()
  {
    $trm_value  = 0;
    $vig        = '';
    $user_agent = 'WordPress/' . get_bloginfo('version') . '; ' . home_url();

    $res = wp_remote_get('https://www.datos.gov.co/resource/ceyp-9c7c.json?$order=vigenciadesde%20DESC&$limit=1', [
      'timeout' => 15,
      'headers' => [
        'Accept'     => 'application/json',
        'User-Agent' => $user_agent,
      ],
    ]);

    if (!is_wp_error($res) && wp_remote_retrieve_response_code($res) >= 200 && wp_remote_retrieve_response_code($res) < 300) {
      $json = json_decode(wp_remote_retrieve_body($res), true);
      if (is_array($json) && !empty($json[0])) {
        $trm_value = isset($json[0]['valor']) ? floatval($json[0]['valor']) : 0;
        $vig       = $json[0]['vigenciadesde'] ?? '';
      }
    }

    if ($trm_value <= 0) {
      $res = wp_remote_get('https://co.dolarapi.com/v1/trm', [
        'timeout' => 10,
        'headers' => [
          'Accept'     => 'application/json',
          'User-Agent' => $user_agent,
        ],
      ]);

      if (!is_wp_error($res) && wp_remote_retrieve_response_code($res) >= 200 && wp_remote_retrieve_response_code($res) < 300) {
        $json = json_decode(wp_remote_retrieve_body($res), true);
        if (is_array($json) && isset($json['valor'])) {
          $trm_value = floatval($json['valor']);
          $vig       = $json['fechaActualizacion'] ?? '';
        }
      }
    }

    if ($trm_value <= 0) {
      return new WP_Error('davipay_trm_failed', 'No se pudo obtener la TRM de ninguna fuente.');
    }

    return [
      'trm'           => $trm_value,
      'vigenciadesde' => $vig,
      'fetched_at'    => time(),
    ];
  }

  public function get_today()
  {
    $cached = get_transient($this->transient_key);
    if (is_array($cached) && !empty($cached['trm'])) {
      return $cached;
    }

    $fresh = $this->fetch_remote();
    if (!is_wp_error($fresh) && !empty($fresh['trm'])) {
      set_transient($this->transient_key, $fresh, 12 * HOUR_IN_SECONDS);
      return $fresh;
    }

    return [
      'trm'           => 4000,
      'vigenciadesde' => '',
      'fetched_at'    => 0,
      'fallback'      => true,
    ];
  }
}
