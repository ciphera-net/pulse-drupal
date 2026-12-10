<?php

namespace Drupal\Tests\pulse_analytics\Unit;

use Drupal\pulse_analytics\TagBuilder;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the tag builder.
 *
 * TagBuilder touches no Drupal service, so these assertions run without a
 * container. What they cannot prove is what the render arrays below turn into
 * once Drupal renders them — that is TagRenderTest's job, and it is the check
 * that actually matters.
 *
 * @group pulse_analytics
 */
class TagBuilderTest extends UnitTestCase {

  /**
   * Normalising keeps the host and drops everything around it.
   */
  public function testNormalizeDomainStripsEverythingButTheHost() {
    $this->assertSame('example.com', TagBuilder::normalizeDomain('https://example.com/docs?a=1#b'));
    $this->assertSame('example.com', TagBuilder::normalizeDomain('http://example.com:8080'));
    $this->assertSame('example.com', TagBuilder::normalizeDomain('  ExAmPle.COM  '));
    $this->assertSame('www.example.com', TagBuilder::normalizeDomain('www.example.com.'));
  }

  /**
   * Ordinary registrable hostnames are accepted.
   */
  public function testIsValidDomainAcceptsRegistrableHostnames() {
    $this->assertTrue(TagBuilder::isValidDomain('example.com'));
    $this->assertTrue(TagBuilder::isValidDomain('docs.example.co.uk'));
    $this->assertTrue(TagBuilder::isValidDomain('my-site.dev'));
  }

  /**
   * Anything that is not a registrable hostname is rejected.
   */
  public function testIsValidDomainRejectsEverythingElse() {
    // A bare label, so "localhost" can never be registered as a site.
    $this->assertFalse(TagBuilder::isValidDomain('localhost'));
    $this->assertFalse(TagBuilder::isValidDomain('-bad.com'));
    $this->assertFalse(TagBuilder::isValidDomain('example.123'));
    $this->assertFalse(TagBuilder::isValidDomain(''));
    // Anything that could break out of an HTML attribute.
    $this->assertFalse(TagBuilder::isValidDomain('example.com" onload="x'));
    $this->assertFalse(TagBuilder::isValidDomain('example.com x'));
    $this->assertFalse(TagBuilder::isValidDomain('example.com>'));
  }

  /**
   * A configured domain produces one tag carrying it.
   */
  public function testBuildsOneTagWithTheDomain() {
    $tags = TagBuilder::buildHeadTags('example.com');
    $this->assertCount(1, $tags);
    [$element, $key] = $tags[0];
    $this->assertSame('pulse_analytics_tracker', $key);
    $this->assertSame('html_tag', $element['#type']);
    $this->assertSame('script', $element['#tag']);
    // '' and not NULL: it is what makes this render as <script></script>
    // rather than a self-closing tag, which would swallow the rest of the head.
    $this->assertSame('', $element['#value']);
    $this->assertSame(
      ['defer' => TRUE, 'data-domain' => 'example.com', 'src' => TagBuilder::SCRIPT_URL],
      $element['#attributes']
    );
  }

  /**
   * Defer is passed as a boolean, so Drupal emits a bare attribute.
   */
  public function testDeferIsBooleanSoDrupalEmitsBareAttribute() {
    $tags = TagBuilder::buildHeadTags('example.com');
    $this->assertTrue($tags[0][0]['#attributes']['defer']);
    $this->assertNotSame('defer', $tags[0][0]['#attributes']['defer']);
  }

  /**
   * A domain is normalised before it reaches the attribute.
   */
  public function testNormalisesTheDomainOnTheWayIn() {
    $tags = TagBuilder::buildHeadTags('HTTPS://Example.COM/some/path');
    $this->assertSame('example.com', $tags[0][0]['#attributes']['data-domain']);
  }

  /**
   * No domain means no data-domain attribute, not an empty one.
   */
  public function testOmitsDataDomainWhenThereIsNoneToUse() {
    foreach (['', '   '] as $empty) {
      $tags = TagBuilder::buildHeadTags($empty);
      $this->assertArrayNotHasKey('data-domain', $tags[0][0]['#attributes']);
    }
  }

  /**
   * A domain that survived the form must never reach the attribute.
   *
   * An imported config or a hand-edited YAML can carry one. Dropping it leaves
   * a working install that auto-detects, which is strictly better than
   * injecting rubbish.
   */
  public function testDropsInvalidDomainRatherThanInjectingIt() {
    $tags = TagBuilder::buildHeadTags('bad" onload="alert(1)');
    $this->assertArrayNotHasKey('data-domain', $tags[0][0]['#attributes']);
    $this->assertSame(TagBuilder::SCRIPT_URL, $tags[0][0]['#attributes']['src']);
  }

  /**
   * A custom API origin rides on the tag, without trailing slashes.
   */
  public function testCarriesCustomApiOriginWithTrailingSlashesStripped() {
    $tags = TagBuilder::buildHeadTags('example.com', 'https://proxy.example.com//');
    $this->assertSame('https://proxy.example.com', $tags[0][0]['#attributes']['data-api']);
  }

  /**
   * No custom API origin means no data-api attribute.
   */
  public function testOmitsDataApiByDefault() {
    $tags = TagBuilder::buildHeadTags('example.com');
    $this->assertArrayNotHasKey('data-api', $tags[0][0]['#attributes']);
  }

  /**
   * The builder returns exactly one tag, whatever the options.
   *
   * Drupal uses the html_head key to deduplicate, and the interactions script
   * is loaded by the core script itself, so no second tag may appear.
   */
  public function testReturnsExactlyOneTag() {
    $tags = TagBuilder::buildHeadTags('example.com', 'https://proxy.example.com');
    $this->assertCount(1, $tags);
    $this->assertSame('pulse_analytics_tracker', $tags[0][1]);
    $this->assertSame(
      [
        'defer' => TRUE,
        'data-domain' => 'example.com',
        'data-api' => 'https://proxy.example.com',
        'src' => TagBuilder::SCRIPT_URL,
      ],
      $tags[0][0]['#attributes']
    );
  }

  /**
   * The tag points at js.ciphera.net and nowhere else.
   */
  public function testPointsAtJsCipheraNetAndNowhereElse() {
    $this->assertSame('https://js.ciphera.net/script.js', TagBuilder::SCRIPT_URL);
  }

  /**
   * An https origin is accepted, with one trailing slash dropped.
   */
  public function testNormalizeServerAcceptsAnHttpsOrigin() {
    $this->assertSame('https://analytics.example.com', TagBuilder::normalizeServer('https://analytics.example.com'));
    $this->assertSame('https://analytics.example.com', TagBuilder::normalizeServer('https://analytics.example.com/'));
    $this->assertSame('https://analytics.example.com:8443', TagBuilder::normalizeServer('  HTTPS://Analytics.Example.COM:8443/  '));
    $this->assertSame('https://192.168.1.10', TagBuilder::normalizeServer('https://192.168.1.10'));
    $this->assertSame('https://localhost:8443', TagBuilder::normalizeServer('https://localhost:8443'));
  }

  /**
   * An empty setting means Pulse Cloud.
   */
  public function testNormalizeServerTreatsEmptyAsPulseCloud() {
    $this->assertSame('', TagBuilder::normalizeServer(''));
    $this->assertSame('', TagBuilder::normalizeServer('   '));
  }

  /**
   * Anything but an https origin is refused.
   */
  public function testNormalizeServerRefusesAnythingButAnHttpsOrigin() {
    $refused = [
      'http://analytics.example.com',
      'analytics.example.com',
      'ftp://analytics.example.com',
      'https://',
      'https://analytics.example.com/pulse',
      'https://analytics.example.com//',
      'https://analytics.example.com/?a=1',
      'https://analytics.example.com?a=1',
      'https://analytics.example.com#top',
      'https://user@analytics.example.com',
      'https://analytics.example.com:',
      'https://analytics.example.com:0',
      'https://analytics.example.com:65536',
      'https://-bad.example.com',
      'https://analytics..example.com',
      'https://[::1]',
      'https://analytics.example.com" onload="x',
      'https://analytics example.com',
    ];
    foreach ($refused as $value) {
      $this->assertNull(TagBuilder::normalizeServer($value), $value);
    }
  }

  /**
   * An empty server leaves the tag exactly as it was before the setting.
   */
  public function testAnEmptyServerLeavesTheTagAsItWas() {
    $this->assertSame(TagBuilder::buildHeadTags('example.com'), TagBuilder::buildHeadTags('example.com', '', ''));
    $this->assertSame(TagBuilder::buildHeadTags(''), TagBuilder::buildHeadTags('', '', '  '));
    $this->assertSame(
      TagBuilder::buildHeadTags('example.com', 'https://proxy.example.com'),
      TagBuilder::buildHeadTags('example.com', 'https://proxy.example.com', '')
    );
  }

  /**
   * A self-hosted server serves the script and receives the events.
   */
  public function testSelfHostedServerServesTheScriptAndReceivesTheEvents() {
    $tags = TagBuilder::buildHeadTags('example.com', '', 'https://analytics.example.com/');
    $this->assertCount(1, $tags);
    $this->assertSame('pulse_analytics_tracker', $tags[0][1]);
    $this->assertSame(
      [
        'defer' => TRUE,
        'data-domain' => 'example.com',
        'data-api' => 'https://analytics.example.com',
        'src' => 'https://analytics.example.com/script.js',
      ],
      $tags[0][0]['#attributes']
    );
  }

  /**
   * With a self-hosted server set, the events go to that server.
   */
  public function testServerTakesPrecedenceOverCustomApiOrigin() {
    $tags = TagBuilder::buildHeadTags('example.com', 'https://proxy.example.com', 'https://analytics.example.com');
    $this->assertSame('https://analytics.example.com', $tags[0][0]['#attributes']['data-api']);
    $this->assertSame('https://analytics.example.com/script.js', $tags[0][0]['#attributes']['src']);
  }

  /**
   * A server address that is not an https origin adds no tag at all.
   *
   * Only an imported or hand-edited configuration can hold one, because the
   * settings form refuses it. Sending the visits to Pulse Cloud instead would
   * send them somewhere the site owner did not choose.
   */
  public function testAnInvalidServerAddsNoTag() {
    $this->assertSame([], TagBuilder::buildHeadTags('example.com', '', 'http://analytics.example.com'));
    $this->assertSame([], TagBuilder::buildHeadTags('example.com', '', 'https://analytics.example.com/pulse'));
  }

}
