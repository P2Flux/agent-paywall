<?php
/**
 * The offline suite: the pure parts - what a request costs and who is an agent.
 *
 *   php tests/unit.php
 *
 * @package P2Flux_Agent_Paywall
 */

define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../includes/class-p2flux-ap-rules.php';
require __DIR__ . '/../includes/class-p2flux-ap-detector.php';
require __DIR__ . '/../includes/class-p2flux-ap-botauth.php';
require __DIR__ . '/../includes/class-p2flux-ap-files.php';
require __DIR__ . '/../includes/class-p2flux-ap-cache.php';
require __DIR__ . '/../includes/class-p2flux-ap-settings.php';

$failures = 0;
$checks   = 0;

/**
 * Assert one thing.
 *
 * @param string $label     What is proven.
 * @param bool   $condition The proof.
 * @param string $detail    Shown on failure.
 * @return void
 */
function check( $label, $condition, $detail = '' ) {
	global $failures, $checks;
	$checks++;
	if ( $condition ) {
		echo "  ok    {$label}\n";
		return;
	}
	$failures++;
	echo "  FAIL  {$label}" . ( '' !== $detail ? "  -- {$detail}" : '' ) . "\n";
}

echo "prices\n";
foreach (
	array(
		array( '0.05', '0.05' ),
		array( '0.050000', '0.05' ),
		array( ' 1 ', '1' ),
		array( '0,25', '0.25' ),
		array( '2.5', '2.5' ),
		array( '0.01', '0.01' ),
		array( '1000', '1000' ),
		array( '007.10', '7.1' ),
		array( 3, '3' ),
		array( '0.009', '0.009' ),
		array( '0.001', '0.001' ),
		array( '0.0009', null ),
		array( '0', null ),
		array( '0.00', null ),
		array( '1000.000001', null ),
		array( '-1', null ),
		array( '1e2', null ),
		array( '0.1234567', null ),
		array( '.5', null ),
		array( '5.', null ),
		array( 'abc', null ),
		array( '', null ),
		array( 0.05, null ),
		array( null, null ),
		array( array( '1' ), null ),
		array( '12345', null ),
		array( '1 000', null ),
	) as $case
) {
	$got = P2Flux_AP_Rules::normalise_price( $case[0] );
	check( 'normalise_price(' . var_export( $case[0], true ) . ') = ' . var_export( $case[1], true ), $got === $case[1], 'got ' . var_export( $got, true ) );
}
check( 'units: 0.05 is 50000', 50000 === P2Flux_AP_Rules::units( '0.05' ) );
check( 'units: 1000 is 1e9', 1000000000 === P2Flux_AP_Rules::units( '1000' ) );
check( 'units: 0.000001 is 1', 1 === P2Flux_AP_Rules::units( '0.000001' ) );
check( 'units: 7.1 is 7100000', 7100000 === P2Flux_AP_Rules::units( '7.1' ) );
check( 'format: 50000 is 0.05', '0.05' === P2Flux_AP_Rules::format_units( 50000 ) );
check( 'format: 0 is 0.00', '0.00' === P2Flux_AP_Rules::format_units( 0 ) );
check( 'format: 1 is 0.000001', '0.000001' === P2Flux_AP_Rules::format_units( 1 ) );
check( 'format: 12500000 is 12.50', '12.50' === P2Flux_AP_Rules::format_units( 12500000 ) );
check( 'format: 1000000 is 1.00', '1.00' === P2Flux_AP_Rules::format_units( 1000000 ) );

echo "price of a post\n";
$s = array(
	'default_price'   => '0.05',
	'paid_post_types' => array( 'post' ),
	'paid_categories' => array( 7 ),
	'paid_routes'     => array( '/shop/v1/' ),
);
$none = array( 'default_price' => '0.05', 'paid_post_types' => array(), 'paid_categories' => array(), 'paid_routes' => array() );
check( 'own price wins over the type', '0.2' === P2Flux_AP_Rules::price_for_post( $s, '0.20', 'post', array() ) );
check( 'own 0 makes a paid type free', null === P2Flux_AP_Rules::price_for_post( $s, '0', 'post', array( 7 ) ) );
check( 'own price makes a free type paid', '1' === P2Flux_AP_Rules::price_for_post( $none, '1', 'page', array() ) );
check( 'paid type, no own price: default', '0.05' === P2Flux_AP_Rules::price_for_post( $s, '', 'post', array() ) );
check( 'unpaid type: free', null === P2Flux_AP_Rules::price_for_post( $s, '', 'page', array() ) );
$cat = array( 'default_price' => '0.05', 'paid_post_types' => array(), 'paid_categories' => array( 7 ), 'paid_routes' => array() );
check( 'paid category: default', '0.05' === P2Flux_AP_Rules::price_for_post( $cat, '', 'post', array( 3, 7 ) ) );
check( 'other category: free', null === P2Flux_AP_Rules::price_for_post( $cat, '', 'post', array( 3 ) ) );
check( 'category ids as strings still match', '0.05' === P2Flux_AP_Rules::price_for_post( array( 'paid_categories' => array( '7' ) ) + $cat, '', 'post', array( '7' ) ) );
check( 'broken own price falls back to the rules', '0.05' === P2Flux_AP_Rules::price_for_post( $s, 'abc', 'post', array() ) );
check( 'own price below 0.001 falls back to the rules (free here)', null === P2Flux_AP_Rules::price_for_post( $none, '0.0001', 'post', array() ) );
check( 'a sub-cent own price is kept', '0.001' === P2Flux_AP_Rules::price_for_post( $none, '0.001', 'post', array() ) );
check( 'no valid default: nothing is paid by type', null === P2Flux_AP_Rules::price_for_post( array( 'default_price' => 'x' ) + $s, '', 'post', array() ) );
check( 'no valid default: own price still applies', '0.3' === P2Flux_AP_Rules::price_for_post( array( 'default_price' => 'x' ) + $s, '0.3', 'post', array() ) );
check( 'missing settings keys: free, no warning', null === P2Flux_AP_Rules::price_for_post( array(), '', 'post', array() ) );

echo "price of a route\n";
check( 'listed prefix: default', '0.05' === P2Flux_AP_Rules::price_for_route( $s, '/shop/v1/items' ) );
check( 'other route: free', null === P2Flux_AP_Rules::price_for_route( $s, '/other/v1/items' ) );
check( 'prefix is a prefix, not a substring', null === P2Flux_AP_Rules::price_for_route( $s, '/x/shop/v1/' ) );
// WordPress matches REST routes case-insensitively; a paid route must not be free in capitals.
check( 'a listed prefix is matched whatever the case', '0.05' === P2Flux_AP_Rules::price_for_route( $s, '/SHOP/v1/items' ) );
check( '...and a prefix saved in capitals still matches', '0.05' === P2Flux_AP_Rules::price_for_route( array( 'paid_routes' => array( '/Shop/V1/' ) ) + $s, '/shop/v1/items' ) );
check( 'a listed /wp/ prefix is ignored', null === P2Flux_AP_Rules::price_for_route( array( 'paid_routes' => array( '/wp/v2/' ) ) + $s, '/wp/v2/posts' ) );
foreach ( array( '/wp/v2/', '/wp', '/wp/', '/oembed/1.0/', '/wp-site-health/v1/', 'shop/v1', '/sh op/', '/../x', '/shop/./v1', '', '/' ) as $bad ) {
	check( "route_allowed rejects '{$bad}'", ! P2Flux_AP_Rules::route_allowed( $bad ) );
}
foreach ( array( '/shop/v1/', '/shop/v1', '/my-api/v2/data', '/wpx/v1/' ) as $good ) {
	check( "route_allowed accepts '{$good}'", P2Flux_AP_Rules::route_allowed( $good ) );
}

echo "who is an agent\n";
$agents = array(
	'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)',
	'Mozilla/5.0 (compatible; ClaudeBot/1.0; +claudebot@anthropic.com)',
	'Mozilla/5.0 (compatible; Claude-User/1.0; +Claude-User@anthropic.com)',
	'Mozilla/5.0 (compatible; PerplexityBot/1.0; +https://perplexity.ai/perplexitybot)',
	'CCBot/2.0 (https://commoncrawl.org/faq/)',
	'meta-externalagent/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)',
	'P2Flux-MCP/0.1 (+https://p2flux.com)',
	'python-requests/2.32.3',
	'python-httpx/0.27.0',
	'axios/1.7.2',
	'curl/8.5.0',
	'Go-http-client/2.0',
	'node',
	'',
	'   ',
);
foreach ( $agents as $ua ) {
	check( 'agent: ' . ( '' === trim( $ua ) ? '(empty)' : substr( $ua, 0, 60 ) ), P2Flux_AP_Detector::is_agent( $ua, false ) );
}
$people = array(
	'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36',
	'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1',
	'Mozilla/5.0 (X11; Linux x86_64; rv:130.0) Gecko/20100101 Firefox/130.0',
	'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
	'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)',
	'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/13.1.1 Safari/605.1.15 (Applebot/0.1; +http://www.apple.com/go/applebot)',
	'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)',
	'Slackbot-LinkExpanding 1.0 (+https://api.slack.com/robots)',
	'Twitterbot/1.0',
	'nodejs-monitor',
);
foreach ( $people as $ua ) {
	check( 'not an agent: ' . substr( $ua, 0, 60 ), ! P2Flux_AP_Detector::is_agent( $ua, false ) );
}
check( 'a browser that sends a payment is an agent', P2Flux_AP_Detector::is_agent( $people[0], true ) );
check( 'a search engine that sends a payment is an agent', P2Flux_AP_Detector::is_agent( $people[3], true ) );
check( 'a crawler name inside a search engine UA is still not asked to pay', ! P2Flux_AP_Detector::is_agent( 'Googlebot GPTBot', false ) );
check( 'custom signatures replace the list', P2Flux_AP_Detector::is_agent( 'MyAgent/1', false, array( 'myagent' ) ) && ! P2Flux_AP_Detector::is_agent( 'GPTBot', false, array( 'myagent' ) ) );
check( 'junk in the signature list is ignored', ! P2Flux_AP_Detector::is_agent( 'Mozilla/5.0 Firefox', false, array( '', null, 5, array() ) ) );
check( 'a non-string user agent is treated as none', P2Flux_AP_Detector::is_agent( null, false ) );

check( 'a request signed as a bot is an agent, whatever its user agent says', P2Flux_AP_Detector::is_agent( $people[0], false, P2Flux_AP_Detector::SIGNATURES, true ) );
check( 'a search engine that signs its requests is still not asked to pay', ! P2Flux_AP_Detector::is_agent( $people[3], false, P2Flux_AP_Detector::SIGNATURES, true ) );

echo "web server rule for paid files\n";
$pattern = P2Flux_AP_Detector::pattern( array( 'GPTBot', 'curl/', 'Kangaroo Bot', 'a.b', 'x(y)|.*', '', null ) );
check( 'signatures become one expression; dots and spaces escaped; anything that could change the rule dropped', 'GPTBot|curl/|Kangaroo\\ Bot|a\\.b' === $pattern, $pattern );
check( 'every built-in signature is in the rule', count( explode( '|', P2Flux_AP_Detector::pattern() ) ) === count( P2Flux_AP_Detector::SIGNATURES ) );
$rules = implode( "\n", P2Flux_AP_Files::rules( '/blog/index.php', 'GPTBot', array( '2026/09/fish-prices.csv', 'photo.jpg' ) ) );
check( 'the rule sends agents, empty user agents, signed and paying requests for the PRICED files through WordPress', false !== strpos( $rules, '(GPTBot) [NC,OR]' ) && false !== strpos( $rules, '^$ [OR]' ) && false !== strpos( $rules, 'Signature-Agent' ) && false !== strpos( $rules, ')$ /blog/index.php?p2flux_ap_file=$1 [L,QSA]' ), $rules );
preg_match( '#^RewriteRule \^(.+)\$ #m', $rules, $rule );
$hits = static fn( $path ) => 1 === preg_match( '#^' . $rule[1] . '$#', $path );
check( 'a priced file and the image sizes made of it match the rule', $hits( '2026/09/fish-prices.csv' ) && $hits( 'photo.jpg' ) && $hits( 'photo-300x200.jpg' ) && $hits( 'photo-scaled.jpg' ) );
check( 'no other file does: another name, another folder, a longer name, another plugin\'s files', ! $hits( '2026/09/other.csv' ) && ! $hits( '2026/10/fish-prices.csv' ) && ! $hits( 'photo.jpg.php' ) && ! $hits( 'xphoto.jpg' ) && ! $hits( 'woocommerce_uploads/secret.pdf' ) && ! $hits( '2026/09/fish-pricesXcsv' ) );
check( 'no priced files, no rule at all', array() === P2Flux_AP_Files::rules( '/index.php', 'GPTBot', array() ) );
check( 'a path that could change the rule is left out', array() === P2Flux_AP_Files::rules( '/index.php', 'GPTBot', array( 'a b.pdf', '../x.pdf', 'a(b|c).pdf', "a\n.pdf", 'noextension', null ) ) );
$many = P2Flux_AP_Files::rules( '/index.php', 'GPTBot', array_map( static fn( $i ) => "2026/09/file-{$i}.pdf", range( 1, 60 ) ) );
check( 'many files: several rules, each with its conditions, no line too long for Apache', 3 === count( preg_grep( '/^RewriteRule/', $many ) ) && 3 === count( preg_grep( '/Payment-Signature/', $many ) ) && max( array_map( 'strlen', $many ) ) < 8000 );

echo "web bot auth\n";
check( 'key name: the RFC 8037 thumbprint example', 'kPrK_qmxVWaYVA9wwBF6Iuo3vVzz7TxHCTwXBygrS4k' === P2Flux_AP_Botauth::thumbprint( '11qYAYKxCrfVS_7TyWQHOg7hcvPapiMlrwIaaPcHURo' ) );
$pair   = sodium_crypto_sign_keypair();
$x      = rtrim( strtr( base64_encode( sodium_crypto_sign_publickey( $pair ) ), '+/', '-_' ), '=' ); // phpcs:ignore
$jwks   = array( array( 'kty' => 'RSA' ), 'junk', array( 'kty' => 'OKP', 'crv' => 'Ed25519', 'x' => $x ) );
$now    = 1790000000;
$agent  = '"https://agent.test"';
$signed = static function ( $components, $params, $lines, $label = 'sig1' ) use ( $pair ) {
	$inner = '(' . $components . ')' . $params;
	$base  = implode( "\n", $lines ) . "\n\"@signature-params\": " . $inner;
	return array( $label . '=' . $inner, $label . '=:' . base64_encode( sodium_crypto_sign_detached( $base, sodium_crypto_sign_secretkey( $pair ) ) ) . ':' ); // phpcs:ignore
};
$params = ';created=' . $now . ';keyid="' . P2Flux_AP_Botauth::thumbprint( $x ) . '";alg="ed25519";expires=' . ( $now + 300 ) . ';nonce="abc";tag="web-bot-auth"';
$req    = array( 'authority' => 'Shop.example', 'target_uri' => 'https://shop.example/a?b=1', 'method' => 'get', 'path' => '/a', 'signature_agent' => $agent );
list( $in, $sg ) = $signed( '"@authority" "signature-agent"', $params, array( '"@authority": shop.example', '"signature-agent": ' . $agent ) );
$sig             = P2Flux_AP_Botauth::parse( $in, $sg );
check( 'a signed request is read', is_array( $sig ) && 'sig1' === $sig['label'] && array( '"@authority"', '"signature-agent"' ) === $sig['components'] && $now === $sig['created'] );
$base = P2Flux_AP_Botauth::base( $sig, $req );
check( 'a valid signature by a published key is accepted', P2Flux_AP_Botauth::check( $sig, $base, $jwks, $now + 10 ) );
check( 'the same signature for another site is refused', ! P2Flux_AP_Botauth::check( $sig, P2Flux_AP_Botauth::base( $sig, array( 'authority' => 'evil.example' ) + $req ), $jwks, $now + 10 ) );
check( 'claiming to be another agent is refused', ! P2Flux_AP_Botauth::check( $sig, P2Flux_AP_Botauth::base( $sig, array( 'signature_agent' => '"https://chatgpt.com"' ) + $req ), $jwks, $now + 10 ) );
check( 'expired is refused', ! P2Flux_AP_Botauth::check( $sig, $base, $jwks, $now + 400 ) );
check( 'not yet valid is refused', ! P2Flux_AP_Botauth::check( $sig, $base, $jwks, $now - 120 ) );
check( 'a key that is not published is refused', ! P2Flux_AP_Botauth::check( $sig, $base, array( array( 'kty' => 'OKP', 'crv' => 'Ed25519', 'x' => '11qYAYKxCrfVS_7TyWQHOg7hcvPapiMlrwIaaPcHURo' ) ), $now ) );
check( 'no keys: refused', ! P2Flux_AP_Botauth::check( $sig, $base, array(), $now ) );
$long            = str_replace( 'expires=' . ( $now + 300 ), 'expires=' . ( $now + 90000 ), $params );
list( $in, $sg ) = $signed( '"@authority"', $long, array( '"@authority": shop.example' ) );
$sig2            = P2Flux_AP_Botauth::parse( $in, $sg );
check( 'a signature valid for more than a day is refused', is_array( $sig2 ) && ! P2Flux_AP_Botauth::check( $sig2, P2Flux_AP_Botauth::base( $sig2, $req ), $jwks, $now ) );
list( $in, $sg ) = $signed( '"@target-uri" "@method" "@path" "signature-agent";key="sig1"', $params, array( '"@target-uri": https://shop.example/a?b=1', '"@method": GET', '"@path": /a', '"signature-agent";key="sig1": "https://agent.test"' ), 'sig2' );
$sig3            = P2Flux_AP_Botauth::parse( 'other=("@authority");created=1;keyid="k";tag="something-else", ' . $in, 'other=:AAAA:, ' . $sg );
check( 'the web-bot-auth signature is found among others; target, method, path and a named agent entry are covered', is_array( $sig3 ) && 'sig2' === $sig3['label'] && P2Flux_AP_Botauth::check( $sig3, P2Flux_AP_Botauth::base( $sig3, array( 'signature_agent' => 'sig1="https://agent.test"' ) + $req ), $jwks, $now ) );
list( $in, $sg ) = $signed( '"@method"', $params, array( '"@method": GET' ) );
check( 'a signature that does not name this site is not used', null === P2Flux_AP_Botauth::base( P2Flux_AP_Botauth::parse( $in, $sg ), $req ) );
list( $in, $sg ) = $signed( '"@authority" "content-digest"', $params, array( '"@authority": shop.example' ) );
check( 'a signature over something unknown is not used', null === P2Flux_AP_Botauth::base( P2Flux_AP_Botauth::parse( $in, $sg ), $req ) );
foreach (
	array(
		'another tag'       => array( str_replace( 'web-bot-auth', 'other', $in ), $sg ),
		'another algorithm' => array( str_replace( 'ed25519', 'rsa-pss-sha512', $in ), $sg ),
		'no expiry'         => array( preg_replace( '/;expires=\d+/', '', $in ), $sg ),
		'no signature'      => array( $in, '' ),
		'a short signature' => array( $in, 'sig1=:AAAA:' ),
		'another label'     => array( $in, str_replace( 'sig1=', 'sig9=', $sg ) ),
		'not a string'      => array( null, $sg ),
		'far too long'      => array( $in . str_repeat( ' ', 3000 ), $sg ),
	) as $what => $pair_of
) {
	check( 'not read: ' . $what, null === P2Flux_AP_Botauth::parse( $pair_of[0], $pair_of[1] ) );
}
check( 'agent host: a plain string', 'chatgpt.com' === P2Flux_AP_Botauth::agent_host( '"https://chatgpt.com"' ) );
check( 'agent host: a named entry', 'agent.bot.goog' === P2Flux_AP_Botauth::agent_host( 'sig1="https://Agent.Bot.goog/"' ) );
check( 'agent host: http, a path, an address with a user name - none', '' === P2Flux_AP_Botauth::agent_host( '"http://a.test"' ) . P2Flux_AP_Botauth::agent_host( '"https://a.test/x"' ) . P2Flux_AP_Botauth::agent_host( '"https://u@a.test"' ) . P2Flux_AP_Botauth::agent_host( null ) );

echo "access tokens\n";
$t1 = str_repeat( 'A', 21 ) . '-' . str_repeat( 'b', 20 ) . '_';
$t2 = str_repeat( 'z', 43 );
check( 'one token', array( $t1 ) === P2Flux_AP_Rules::access_tokens( $t1 ) );
check( 'a list with spaces, duplicates once', array( $t1, $t2 ) === P2Flux_AP_Rules::access_tokens( " {$t1} ,{$t2}, {$t1}" ) );
check( 'at most ten', 10 === count( P2Flux_AP_Rules::access_tokens( implode( ',', array_map( static fn( $i ) => str_pad( (string) $i, 43, 'x' ), range( 1, 12 ) ) ) ) ) );
foreach (
	array(
		'too short'           => substr( $t1, 1 ),
		'too long'            => $t1 . 'a',
		'base64 not base64url' => str_replace( '-', '+', $t1 ),
		'padding'             => substr( $t1, 1 ) . '=',
		'not a string'        => null,
		'empty'               => '',
		'a huge header'       => str_repeat( $t1 . ',', 30 ),
	) as $what => $header
) {
	check( 'no token: ' . $what, array() === P2Flux_AP_Rules::access_tokens( $header ) );
}
check( 'the good one survives junk around it', array( $t2 ) === P2Flux_AP_Rules::access_tokens( "junk, {$t2}, <script>" ) );


echo "page caches\n";
echo "preview summary\n";
$long = str_repeat( 'word ', 150 );
check( 'own excerpt is used as written', 'A short teaser.' === P2Flux_AP_Rules::summary( 'A short <b>teaser</b>.', $long ) );
$auto = P2Flux_AP_Rules::summary( '', '<p>[gallery ids="1"]Intro</p><script>x()</script> ' . $long );
check( 'no excerpt: first 40 words, shortcodes and scripts gone', 0 === strpos( $auto, 'Intro word' ) && 40 === count( explode( ' ', rtrim( $auto, "\u{2026}" ) ) ) && false === strpos( $auto, 'x()' ) && false === strpos( $auto, 'gallery' ), $auto );
check( 'a short post is never given away: no summary', '' === P2Flux_AP_Rules::summary( '', 'Only   this &amp; that, a short post of twelve words in total here.' ) );
check( 'a mid-size post: a third of it at most', "a b c d e f\u{2026}" === P2Flux_AP_Rules::summary( '', 'a b c d e f g h i j k l m n o p q r' ) );
check( 'own excerpt: entities decoded, kept whole', 'Only this &.' === P2Flux_AP_Rules::summary( 'Only   this &amp;.', 'x' ) );
check( 'never longer than 400 characters', mb_strlen( P2Flux_AP_Rules::summary( str_repeat( 'x', 900 ), '' ) ) <= 400 );
check( 'unknown shortcode: its enclosed text never shows', false === strpos( P2Flux_AP_Rules::summary( '', '[members_only]SECRET-KEY-123[/members_only] ' . $long ), 'SECRET' ) );
$cjk = str_repeat( '日本語の文章です', 40 );
$sum = P2Flux_AP_Rules::summary( '', $cjk );
check( 'text without spaces: a third at most, in characters', '' !== $sum && mb_strlen( $sum ) <= 121 && mb_strlen( $sum ) - 1 <= intdiv( mb_strlen( $cjk ), 3 ), (string) mb_strlen( $sum ) );
echo "site pass\n";
$key  = 'k1';
$tok  = P2Flux_AP_Rules::pass_token( 2000000000, $key, 'abcd' );
check( 'token is the access-token format', 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/', $tok ), $tok );
check( 'valid until its expiry', 2000000000 === P2Flux_AP_Rules::pass_expires( $tok, $key, 1900000000 ) );
check( 'expired: refused', null === P2Flux_AP_Rules::pass_expires( $tok, $key, 2000000000 ) );
check( 'another site\'s key: refused', null === P2Flux_AP_Rules::pass_expires( $tok, 'k2', 1900000000 ) );
$raw    = base64_decode( strtr( $tok, '-_', '+/' ) . '=' );
$longer = rtrim( strtr( base64_encode( pack( 'N', 2100000000 ) . substr( $raw, 4 ) ), '+/', '-_' ), '=' );
check( 'expiry changed by hand: refused', null === P2Flux_AP_Rules::pass_expires( $longer, $key, 1900000000 ) );
check( 'garbage: refused', null === P2Flux_AP_Rules::pass_expires( str_repeat( 'A', 43 ), $key, 0 ) && null === P2Flux_AP_Rules::pass_expires( 'short', $key, 0 ) );
check( 'pass off by default', '' === P2Flux_AP_Settings::defaults()['pass_price'] );

check( 'off by default', 'no' === P2Flux_AP_Settings::defaults()['preview'] );

// The few WordPress functions P2Flux_AP_Cache::sync() and purge() touch, recorded.
$GLOBALS['wp_calls']   = array();
$GLOBALS['wp_options'] = array();
$GLOBALS['wp_home']    = sys_get_temp_dir() . '/p2flux-ap-unit-' . getmypid() . '/';
@mkdir( $GLOBALS['wp_home'] );
function wp_strip_all_tags( $text ) { return trim( strip_tags( (string) preg_replace( '@<(script|style)[^>]*?>.*?</\1>@si', '', (string) $text ) ) ); } // As WordPress core.
function __( $text ) { return $text; }
function apply_filters( $hook, $value ) { return $value; }
function do_action( $hook ) { $GLOBALS['wp_calls'][] = $hook; }
function get_option( $name, $default = false ) { return $GLOBALS['wp_options'][ $name ] ?? $default; }
function update_option( $name, $value ) { $GLOBALS['wp_options'][ $name ] = $value; }
function delete_option( $name ) { unset( $GLOBALS['wp_options'][ $name ] ); }
function get_home_path() { return $GLOBALS['wp_home']; }
function wp_is_writable( $path ) { return is_writable( $path ); }
foreach ( array( 'rocket_clean_domain', 'flush_rocket_htaccess', 'rocket_generate_config_file', 'w3tc_flush_all', 'wp_cache_clear_cache' ) as $fn ) {
	eval( "function {$fn}() { \$GLOBALS['wp_calls'][] = '{$fn}'; }" ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test stubs.
}
$pattern = P2Flux_AP_Detector::pattern();
$lines   = P2Flux_AP_Cache::rules( $pattern );
$rule    = implode( "\n", $lines );
check( 'LiteSpeed rule is inert without LiteSpeed', '<IfModule LiteSpeed>' === $lines[0] && '</IfModule>' === end( $lines ) );
check( 'every agent user agent skips the cache', false !== strpos( $rule, 'RewriteCond %{HTTP_USER_AGENT} (' . $pattern . ') [NC,OR]' ) );
foreach ( array( 'ClaudeBot', 'ChatGPT-User', 'PerplexityBot', 'GPTBot', 'curl/' ) as $ua ) {
	check( "the rule names {$ua}", false !== strpos( $rule, $ua ) );
}
check( 'no user agent and "node" skip the cache', false !== strpos( $rule, 'RewriteCond %{HTTP_USER_AGENT} ^(node)?$ [NC,OR]' ) );
check( 'a payment header skips the cache', false !== strpos( $rule, '%{HTTP:Payment-Signature} !^$ [OR]' ) && false !== strpos( $rule, '%{HTTP:X-Payment} !^$' ) );
check( 'the last condition has no [OR]', 1 === preg_match( '/!\^\$\nRewriteRule \.\* - \[E=Cache-Control:no-cache\]/', $rule ) );
$m = array();
preg_match( '/\(([^)]*)\) \[NC,OR\]/', $rule, $m );
$regex = '#' . str_replace( '#', '\#', $m[1] ) . '#i';
check( 'the rule matches the agents the gate charges', 1 === preg_match( $regex, 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)' ) && 1 === preg_match( $regex, 'Mozilla/5.0 (compatible; Kangaroo Bot/1.0)' ) );
check( '...and not a browser', 0 === preg_match( $regex, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36' ) );
check( 'WP Rocket gets the agents as rejected user agents', in_array( 'ClaudeBot', P2Flux_AP_Cache::rocket_reject_ua( array( 'x' ) ), true ) );

$wp      = "# BEGIN WordPress\nRewriteEngine On\nRewriteRule . /index.php [L]\n# END WordPress\n";
$added   = P2Flux_AP_Cache::with_block( $wp, $lines );
check( 'block goes first, above WordPress', 0 === strpos( $added, "# BEGIN P2Flux Agent Paywall\n<IfModule LiteSpeed>" ) && str_ends_with( $added, $wp ) );
check( 'adding twice changes nothing', $added === P2Flux_AP_Cache::with_block( $added, $lines ) );
$other   = P2Flux_AP_Cache::with_block( $added, array( '# changed' ) );
check( 'a changed rule replaces the block, once', 1 === substr_count( $other, '# BEGIN P2Flux Agent Paywall' ) && false !== strpos( $other, '# changed' ) && false === strpos( $other, 'IfModule' ) );
check( 'removing leaves the file as it was', $wp === P2Flux_AP_Cache::with_block( $added, array() ) );
check( 'removing twice changes nothing', $wp === P2Flux_AP_Cache::with_block( $wp, array() ) );
check( 'Windows line ends: removed too', $wp === P2Flux_AP_Cache::with_block( str_replace( "\n", "\r\n", P2Flux_AP_Cache::with_block( '', $lines ) ) . $wp, array() ) );
check( 'another plugin\'s block is left alone', false !== strpos( P2Flux_AP_Cache::with_block( "# BEGIN LSCACHE\nx\n# END LSCACHE\n", array() ), 'LSCACHE' ) );

$file = $GLOBALS['wp_home'] . '.htaccess';
file_put_contents( $file, $wp );
P2Flux_AP_Cache::sync();
check( 'sync writes the block', $added === file_get_contents( $file ) );
check( 'a new rule purges every active cache', array( 'litespeed_purge_all', 'flush_rocket_htaccess', 'rocket_generate_config_file', 'rocket_clean_domain', 'w3tc_flush_all', 'wp_cache_clear_cache' ) === $GLOBALS['wp_calls'], implode( ',', $GLOBALS['wp_calls'] ) );
$GLOBALS['wp_calls'] = array();
P2Flux_AP_Cache::sync();
check( 'sync again: file the same, no purge', $added === file_get_contents( $file ) && array() === $GLOBALS['wp_calls'] );
check( 'in place', P2Flux_AP_Cache::in_place() );
P2Flux_AP_Cache::sync( true );
check( 'removing restores the file and purges', $wp === file_get_contents( $file ) && in_array( 'litespeed_purge_all', $GLOBALS['wp_calls'], true ) && ! isset( $GLOBALS['wp_options'][ P2Flux_AP_Cache::OPTION ] ) );
check( 'WP Rocket does not get the agents while they are removed', array( 'x' ) === P2Flux_AP_Cache::rocket_reject_ua( array( 'x' ) ) );
$GLOBALS['wp_calls'] = array();
P2Flux_AP_Cache::sync( true );
check( 'removing twice: nothing to do', $wp === file_get_contents( $file ) && array() === $GLOBALS['wp_calls'] );
chmod( $file, 0444 );
$GLOBALS['wp_calls'] = array();
if ( ! is_writable( $file ) ) {
	P2Flux_AP_Cache::sync();
	check( 'a read-only .htaccess is not touched (the page shows the lines)', $wp === file_get_contents( $file ) && ! P2Flux_AP_Cache::in_place() );
}
chmod( $file, 0644 );
unlink( $file );
rmdir( $GLOBALS['wp_home'] );

echo "setup test\n";
$valid = array( 'payment-required' => base64_encode( json_encode( array( 'x402Version' => 2, 'accepts' => array( array( 'scheme' => 'exact' ) ) ) ) ) );
check( '402 with a valid PAYMENT-REQUIRED is ok', 'ok' === P2Flux_AP_Cache::classify( 402, $valid )['state'] );
check( '402 without one is not ok', 'unknown' === P2Flux_AP_Cache::classify( 402, array() )['state'] );
check( '402 with junk is not ok', 'unknown' === P2Flux_AP_Cache::classify( 402, array( 'payment-required' => 'e30=' ) )['state'] );
check( '200 is free', 'free' === P2Flux_AP_Cache::classify( 200, array() )['state'] );
check( '429 is blocked', 'blocked' === P2Flux_AP_Cache::classify( 429, array() )['state'] );
check( '403 is blocked', 'blocked' === P2Flux_AP_Cache::classify( 403, array() )['state'] );
check( 'no answer is unknown', 'unknown' === P2Flux_AP_Cache::classify( '', array() )['state'] );
check( 'x-litespeed-cache names LiteSpeed', 'litespeed' === P2Flux_AP_Cache::classify( 200, array( 'x-litespeed-cache' => 'hit' ) )['cache'] );
check( 'cf-cache-status HIT names Cloudflare', 'cloudflare' === P2Flux_AP_Cache::detect( array( 'cf-cache-status' => 'HIT' ) ) );
check( 'cf-cache-status DYNAMIC is not a cache', '' === P2Flux_AP_Cache::detect( array( 'cf-cache-status' => 'DYNAMIC' ) ) );
check( 'x-cache HIT names a proxy', 'proxy' === P2Flux_AP_Cache::detect( array( 'x-cache' => 'HIT from cdn' ) ) );
check( 'WP Rocket from its page footer', 'wp-rocket' === P2Flux_AP_Cache::detect( array(), '<!-- This website is like a Rocket -->' ) );
check( 'nothing: no cache named', '' === P2Flux_AP_Cache::detect( array( 'server' => 'nginx' ) ) );
$ok   = array( 'state' => 'ok', 'cache' => '' );
$free = array( 'state' => 'free', 'cache' => 'litespeed' );
$v    = P2Flux_AP_Settings::verdict( array( $ok, $ok, $ok ), 'https://x.test/p/' );
check( 'verdict: 402 twice is working', true === $v['ok'] && false !== strpos( $v['message'], 'Working' ) );
$v = P2Flux_AP_Settings::verdict( array( $ok, $free, $ok ), 'https://x.test/p/' );
check( 'verdict: cached 200 names the cache and what to do', false === $v['ok'] && false !== strpos( $v['message'], 'serves paid pages to agents for free' ) && false !== strpos( $v['message'], 'LiteSpeed Cache' ) && false !== strpos( $v['message'], 'Purge All' ) );
$v = P2Flux_AP_Settings::verdict( array( array( 'state' => 'free', 'cache' => '' ), array( 'state' => 'free', 'cache' => '' ), array( 'state' => 'free', 'cache' => '' ) ), 'https://x.test/p/' );
check( 'verdict: free even past the cache says so', false === $v['ok'] && false !== strpos( $v['message'], 'even past the page cache' ) );
$v = P2Flux_AP_Settings::verdict( array( array( 'state' => 'blocked', 'cache' => '' ), array( 'state' => 'blocked', 'cache' => '' ), array( 'state' => 'blocked', 'cache' => '' ) ), 'https://x.test/p/' );
check( 'verdict: 429/403 says the host blocks agents', false === $v['ok'] && false !== strpos( $v['message'], 'blocks AI agents before WordPress' ) );
$v = P2Flux_AP_Settings::verdict( array( array( 'state' => 'unknown', 'cache' => '' ), array( 'state' => 'unknown', 'cache' => '' ), array( 'state' => 'unknown', 'cache' => '' ) ), 'https://x.test/p/' );
check( 'verdict: anything else could not check', null === $v['ok'] );

// The whole test against mocked HTTP: a person, an agent twice, an agent past the cache.
class P2Flux_AP_Gate { public static function price_of( $post ) { return '0.05'; } } // phpcs:ignore
function get_posts() { return array( (object) array( 'ID' => 1 ) ); }
function get_permalink() { return 'https://x.test/p/'; }
function add_query_arg( $k, $v, $url ) { return $url . '?' . $k . '=' . $v; }
function wp_rand() { return 7; }
function wp_remote_get( $url, $args ) { $GLOBALS['wp_http'][] = array( $url, $args['user-agent'] ); return array_shift( $GLOBALS['wp_answers'] ); }
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_headers( $r ) { return $r['headers']; }
function wp_remote_retrieve_body( $r ) { return ''; }
$human = array( 'code' => 200, 'headers' => array() );
$paid  = array( 'code' => 402, 'headers' => $valid );
$hit   = array( 'code' => 200, 'headers' => array( 'x-litespeed-cache' => 'hit' ) );
$GLOBALS['wp_http']    = array();
$GLOBALS['wp_answers'] = array( $human, $paid, $paid, $paid );
$v                     = P2Flux_AP_Settings::cache_check();
check( 'cache_check: 402 -> working', true === $v['ok'] );
check( 'cache_check: a person first, then an agent three times, the last past the cache', 4 === count( $GLOBALS['wp_http'] ) && false === strpos( $GLOBALS['wp_http'][0][1], 'GPTBot' ) && false !== strpos( $GLOBALS['wp_http'][3][1], 'GPTBot' ) && 'https://x.test/p/?p2flux_ap_nocache=7' === $GLOBALS['wp_http'][3][0] );
$GLOBALS['wp_answers'] = array( $human, $hit, $hit, $paid );
$v                     = P2Flux_AP_Settings::cache_check();
check( 'cache_check: LiteSpeed hit 200 -> free, named', false === $v['ok'] && false !== strpos( $v['message'], 'LiteSpeed Cache' ) );
$GLOBALS['wp_answers'] = array( $human, array( 'code' => 429, 'headers' => array() ), array( 'code' => 429, 'headers' => array() ), array( 'code' => 429, 'headers' => array() ) );
$v                     = P2Flux_AP_Settings::cache_check();
check( 'cache_check: 429 -> host blocks agents', false === $v['ok'] && false !== strpos( $v['message'], 'blocks AI agents' ) );

echo "\n{$checks} checks, {$failures} failed\n";
exit( $failures ? 1 : 0 );
