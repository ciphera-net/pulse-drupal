<?php

namespace Drupal\pulse_analytics;

/**
 * Builds the Pulse Analytics tag.
 *
 * Pure logic: no Drupal services, no container, no config — everything comes in
 * as arguments and a render array comes out. That is deliberate, so the part
 * that decides what the tag says is unit-testable without a Drupal bootstrap,
 * and so it can be read side by side with the same decisions in the Astro,
 * Framer and Docusaurus integrations.
 *
 * The URL and the domain grammar are copied from those integrations rather
 * than re-derived. Two Pulse install surfaces disagreeing about what the tag
 * looks like is a drift bug waiting to happen.
 */
class TagBuilder {

  /**
   * The Pulse tracker.
   */
  const SCRIPT_URL = 'https://js.ciphera.net/script.js';

  /**
   * A registrable hostname.
   *
   * Labels of letters, digits and hyphens, at least one dot, a letter-only TLD.
   * Deliberately strict — the value lands inside an HTML attribute, and this
   * shape cannot carry a quote, a space or a bracket. Drupal escapes attribute
   * values itself, so this is the second of two guards rather than the only
   * one; it is kept anyway because a domain that cannot be a hostname is a
   * typo, and a typo is an install that reports nothing and looks fine.
   */
  const DOMAIN_PATTERN = '/^(?=.{1,253}$)(?!-)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*\.[a-z]{2,63}$/';

  /**
   * The host of a self-hosted server.
   *
   * Dot-separated labels of letters, digits and hyphens. Looser than
   * DOMAIN_PATTERN on purpose. A server may sit on an internal
   * name or an IPv4 address, and nothing here has to be a site registered in
   * Pulse. It still cannot carry a quote, a space, a bracket or a slash.
   */
  const SERVER_HOST_PATTERN = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/';

  /**
   * Lower-cases a domain and strips a scheme, path, port and trailing dot.
   *
   * Keeps "www." — the Pulse site may be registered either way and the site
   * owner can edit it.
   *
   * @param string $input
   *   Whatever the site owner typed.
   *
   * @return string
   *   The normalised domain.
   */
  public static function normalizeDomain($input) {
    $value = mb_strtolower(trim($input));
    $value = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $value);
    $value = preg_replace('#[/?\#].*$#', '', $value);
    $value = preg_replace('/:.*$/', '', $value);
    return rtrim($value, '.');
  }

  /**
   * Whether a normalised domain is a registrable hostname.
   *
   * @param string $domain
   *   A domain, already through normalizeDomain().
   *
   * @return bool
   *   TRUE when it is safe to put in the tag.
   */
  public static function isValidDomain($domain) {
    return (bool) preg_match(self::DOMAIN_PATTERN, $domain);
  }

  /**
   * Normalises the address of a self-hosted Pulse server (Community Edition).
   *
   * Accepts an https origin only: the scheme, a host and an optional port.
   * One trailing slash is dropped, and the scheme and host are lower-cased,
   * since both are case-insensitive. Anything else (http, a user name, a
   * path, a query, a fragment, a port outside 1 to 65535) is refused.
   *
   * @param string $input
   *   Whatever the site owner typed, or what the configuration holds.
   *
   * @return string|null
   *   '' when the setting is empty (Pulse Cloud), the origin when it is valid,
   *   or NULL when it is not a valid https origin.
   */
  public static function normalizeServer($input) {
    $value = trim((string) $input);
    if ($value === '') {
      return '';
    }
    if (substr($value, -1) === '/') {
      $value = substr($value, 0, -1);
    }
    if (!preg_match('#^https://([^/?\#@:\s]+)(?::([0-9]{1,5}))?$#i', $value, $matches)) {
      return NULL;
    }
    $host = strtolower($matches[1]);
    if (strlen($host) > 253 || !preg_match(self::SERVER_HOST_PATTERN, $host)) {
      return NULL;
    }
    $origin = 'https://' . $host;
    if (isset($matches[2]) && $matches[2] !== '') {
      $port = (int) $matches[2];
      if ($port < 1 || $port > 65535) {
        return NULL;
      }
      $origin .= ':' . $port;
    }
    return $origin;
  }

  /**
   * Builds the head elements for the tag.
   *
   * @param string $domain
   *   The domain the site is registered under in Pulse, or '' to let the
   *   tracker auto-detect the browser's hostname. An invalid non-empty domain
   *   is dropped rather than injected, and the tag falls back to auto-detection
   *   — the same working install, one attribute short.
   * @param string $api
   *   A custom API origin, or '' for the default. Not used when a self-hosted
   *   server is set, because that server receives the events.
   * @param string $server
   *   The address of a self-hosted Pulse server, or '' for Pulse Cloud. When
   *   set, the tag loads <server>/script.js and carries data-api="<server>".
   *
   * @return array[]
   *   A list of [render array, key] pairs, ready to append to
   *   $attachments['#attached']['html_head']: one tag, or none when $server
   *   is not a valid https origin. Falling back to Pulse Cloud in that case
   *   would send the visits somewhere the site owner did not choose, so the
   *   tag is left out instead. The settings form refuses such a value; only
   *   an imported or hand-edited configuration can carry one.
   */
  public static function buildHeadTags($domain, $api = '', $server = '') {
    $server = self::normalizeServer($server);
    if ($server === NULL) {
      return [];
    }

    $attributes = ['defer' => TRUE];

    $domain = self::normalizeDomain((string) $domain);
    if ($domain !== '' && self::isValidDomain($domain)) {
      $attributes['data-domain'] = $domain;
    }

    $api = $server !== '' ? $server : rtrim(trim((string) $api), '/');
    if ($api !== '') {
      $attributes['data-api'] = $api;
    }

    $attributes['src'] = $server !== '' ? $server . '/script.js' : self::SCRIPT_URL;

    // '#value' => '' is what makes this render as <script ...></script> rather
    // than a self-closing tag. A self-closed <script> swallows the rest of the
    // head in every browser.
    $tags = [
      [
        [
          '#type' => 'html_tag',
          '#tag' => 'script',
          '#attributes' => $attributes,
          '#value' => '',
        ],
        'pulse_analytics_tracker',
      ],
    ];

    return $tags;
  }

}
