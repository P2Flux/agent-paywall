<?php
/**
 * Where a request is asked to pay.
 *
 * @package P2Flux_Agent_Paywall
 */

defined( 'ABSPATH' ) || exit;

/**
 * The gate.
 *
 * Humans and logged-in users pass untouched. An agent that opens a paid post or calls a paid route
 * gets HTTP 402 with the x402 requirement; one that sends a payment has it settled by P2Flux BEFORE
 * the content is built. One payment buys one post, once: sent again within minutes it opens that same
 * post, for an agent that lost the answer; anywhere else, and later, it opens nothing. In lists, feeds and REST
 * collections an agent sees the price instead of the text of paid posts.
 */
class P2Flux_AP_Gate {

	/** A real x402 payment header is ~1.1 KB. */
	const MAX_HEADER = 8192;
	/** How long this site remembers a used payment, to answer for it without asking P2Flux. */
	const USED_TTL = DAY_IN_SECONDS;
	/** How long the payment that bought a post opens that same post again: its answer may have been lost. */
	const AGAIN_SECONDS = 600;

	/**
	 * Post paid for in this request: its content is served in full.
	 *
	 * @var int
	 */
	private static $paid_post = 0;

	/**
	 * The REST request is answered without a body, or is not a purchase (HEAD, OPTIONS).
	 *
	 * @var bool
	 */
	private static $bodyless = false;

	/**
	 * Cached answer of is_agent() for this request.
	 *
	 * @var bool|null
	 */
	private static $agent = null;

	/**
	 * Cached answer of has_pass() for this request.
	 *
	 * @var bool|null
	 */
	private static $pass = null;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'template_redirect', array( __CLASS__, 'on_page' ), 0 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'on_rest' ), 10, 3 );
		foreach ( array( 'the_content', 'the_content_feed', 'the_excerpt', 'the_excerpt_rss', 'the_excerpt_embed', 'get_the_excerpt' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'hide_paid' ), 999, 2 );
		}
	}

	/**
	 * Is this request from an AI agent (and not a logged-in user)?
	 *
	 * @return bool
	 */
	public static function is_agent() {
		if ( null === self::$agent ) {
			/**
			 * Filter the user-agent signatures treated as AI agents.
			 *
			 * @param string[] $signatures Substrings, matched case-insensitively.
			 */
			$signatures  = (array) apply_filters( 'p2flux_ap_agent_signatures', P2Flux_AP_Detector::SIGNATURES );
			$user_agent  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
			$has_payment = null !== self::payment_header() || array() !== self::access_tokens();
			self::$agent = ! is_user_logged_in() && P2Flux_AP_Detector::is_agent( $user_agent, $has_payment, $signatures, P2Flux_AP_Botauth::claimed() );
		}
		return self::$agent;
	}

	/**
	 * The agent's payment header: null when it sent none, false when what it sent is not one.
	 *
	 * @return string|false|null
	 */
	private static function payment_header() {
		foreach ( array( 'HTTP_PAYMENT_SIGNATURE', 'HTTP_X_PAYMENT' ) as $key ) {
			if ( ! isset( $_SERVER[ $key ] ) ) {
				continue;
			}
			// Validated, not sanitised: a base64 payment passed on byte for byte, or refused.
			$raw = wp_unslash( $_SERVER[ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$raw = is_string( $raw ) ? trim( $raw ) : '';
			return ( strlen( $raw ) <= self::MAX_HEADER && 1 === preg_match( '/^[A-Za-z0-9+\/]+={0,2}$/', $raw ) ) ? $raw : false;
		}
		return null;
	}

	/**
	 * Access tokens the agent sent (P2Flux-Access-Token), for a membership plugin to check.
	 *
	 * @return string[]
	 */
	public static function access_tokens() {
		$header = isset( $_SERVER['HTTP_P2FLUX_ACCESS_TOKEN'] ) ? wp_unslash( $_SERVER['HTTP_P2FLUX_ACCESS_TOKEN'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated character by character in access_tokens().
		return P2Flux_AP_Rules::access_tokens( $header );
	}

	/**
	 * What an agent may see of a paid post before paying - title and summary - when the owner chose so.
	 *
	 * @param WP_Post|null $post Post.
	 * @return array{title: string, summary: string}|null
	 */
	public static function preview_of( $post ) {
		if ( ! $post instanceof WP_Post || 'attachment' === $post->post_type || 'yes' !== P2Flux_AP_Settings::get()['preview'] ) {
			return null;
		}
		$title = html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES, 'UTF-8' );
		// Registered shortcodes go with what they enclose (members-only text inside one stays hidden), blocks' markup too.
		$text = excerpt_remove_blocks( strip_shortcodes( (string) $post->post_content ) );
		return array(
			'title'   => mb_strlen( $title ) > 120 ? rtrim( mb_substr( $title, 0, 119 ) ) . "\u{2026}" : $title,
			'summary' => P2Flux_AP_Rules::summary( strip_shortcodes( (string) $post->post_excerpt ), $text ),
		);
	}

	/**
	 * The price of a post for agents, or null.
	 *
	 * @param WP_Post $post Post.
	 * @param string  $url  The URL requested; the post's permalink when empty.
	 * @return string|null
	 */
	public static function price_of( $post, $url = '' ) {
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || post_password_required( $post ) || self::has_pass() ) {
			return null;
		}
		$categories = 'post' === $post->post_type ? wp_get_post_categories( $post->ID ) : array();
		$price      = P2Flux_AP_Rules::price_for_post(
			P2Flux_AP_Settings::get(),
			(string) get_post_meta( $post->ID, P2Flux_AP_Metabox::META, true ),
			$post->post_type,
			is_array( $categories ) ? $categories : array()
		);
		/**
		 * Filter what a request costs an agent.
		 *
		 * For membership plugins: price content WordPress does not know as a post (a page that shows
		 * a record selected by a query variable), or return null for content the agent is already
		 * entitled to (see P2Flux_AP_Gate::access_tokens()). Return a price string such as "0.05".
		 *
		 * @param string|null $price Price in USDC, or null for free.
		 * @param WP_Post     $post  The post.
		 * @param string      $url   The URL requested.
		 */
		$price = apply_filters( 'p2flux_ap_price', $price, $post, '' !== $url ? $url : (string) get_permalink( $post ) );
		return null === $price ? null : P2Flux_AP_Rules::normalise_price( $price );
	}

	/**
	 * A single post or page.
	 *
	 * @return void
	 */
	public static function on_page() {
		if ( ! self::is_agent() ) {
			// A person's copy of a paid page: a shared cache that honours Vary keeps it apart from agents.
			// Page caches that ignore Vary are told by P2Flux_AP_Cache to let agents through.
			if ( is_singular() && null !== self::price_of( get_queried_object() ) ) {
				header( 'Vary: User-Agent, PAYMENT-SIGNATURE', false );
			}
			return;
		}
		// What an agent is answered - a list too - may depend on what it paid or holds: never cached,
		// so it is never served to people or to other agents.
		P2Flux_AP_Cache::no_store();
		if ( ! is_singular() ) {
			return;
		}

		$post  = get_queried_object();
		$url   = self::requested_url( $post );
		$price = self::price_of( $post, $url );
		if ( null === $price ) {
			return;
		}

		$decision = self::charge( $price, $url, $post->ID, 'text/html' );
		if ( true === $decision['ok'] ) {
			self::$paid_post = $post->ID;
			if ( self::payment_header() ) {
				// Paid at an address WordPress redirects (no trailing slash, ?p=5): served here, the payment does not open the other one.
				remove_action( 'template_redirect', 'redirect_canonical' );
			}
			return;
		}
		self::send( $decision );
	}

	/**
	 * The URL of the requested single page: its permalink, or the address actually asked for when a
	 * rewrite rule shows something else at it (a record selected by a query variable).
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	private static function requested_url( $post ) {
		$permalink = (string) get_permalink( $post );
		$uri       = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path      = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$query     = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		if ( '' === $path || ( '' === $query && untrailingslashit( (string) wp_parse_url( $permalink, PHP_URL_PATH ) ) === untrailingslashit( $path ) ) ) {
			return $permalink;
		}
		// The address as asked (a query variable can select what is shown), on this site's own origin.
		$home   = wp_parse_url( home_url() );
		$origin = ( $home['scheme'] ?? 'https' ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		return $origin . $path . ( '' === $query ? '' : '?' . $query );
	}

	/**
	 * Answer a request that was not paid: the 402 (or 503, or a refund's receipt), and nothing else.
	 *
	 * @param array $decision From charge().
	 * @return never
	 */
	public static function send( array $decision ) {
		status_header( $decision['status'] );
		foreach ( $decision['headers'] as $name => $value ) {
			header( $name . ': ' . $value );
		}
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Cache-Control: no-store, private' );
		echo wp_json_encode( $decision['body'] );
		exit;
	}

	/**
	 * A REST request: a route the owner made paid, or one paid post by id.
	 *
	 * @param mixed           $result  Earlier result.
	 * @param WP_REST_Server  $server  Server.
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function on_rest( $result, $server, $request ) {
		if ( null !== $result || is_user_logged_in() ) {
			return $result;
		}
		$route = $request->get_route();
		if ( self::has_pass() ) {
			// What a pass opens is paid content: never cached for agents without one.
			P2Flux_AP_Cache::no_store();
		}
		$price = self::has_pass() ? null : P2Flux_AP_Rules::price_for_route( P2Flux_AP_Settings::get(), $route );
		$post  = null;
		if ( null === $price && 'GET' === $request->get_method() && self::is_agent() && preg_match( '#^/wp/v2/([a-z0-9_-]+)/(\d+)$#', $route, $m ) ) {
			$post = get_post( (int) $m[2] );
			$type = $post ? get_post_type_object( $post->post_type ) : null;
			if ( $type && ( $type->rest_base ? $type->rest_base : $post->post_type ) === $m[1] ) {
				$price = self::price_of( $post );
			}
		}
		if ( null === $price ) {
			return $result;
		}
		P2Flux_AP_Cache::no_store();
		// WordPress lets a request name its method itself (_method), so the web server's word is not enough.
		self::$bodyless = in_array( $request->get_method(), array( 'HEAD', 'OPTIONS' ), true );
		$decision       = self::charge( $price, rest_url( ltrim( $route, '/' ) ), $post ? $post->ID : 0, 'application/json' );
		if ( true === $decision['ok'] ) {
			if ( $post ) {
				self::$paid_post = $post->ID;
			}
			return $result;
		}
		$response = new WP_REST_Response( $decision['body'], $decision['status'] );
		foreach ( $decision['headers'] as $name => $value ) {
			$response->header( $name, $value );
		}
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Content of paid posts, for agents that did not pay for them: the price, not the text.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public static function hide_paid( $content, $post = null ) {
		if ( ! self::is_agent() ) {
			return $content;
		}
		// get_the_excerpt passes the post it is for; the other hooks are about the loop's current post.
		$post = $post instanceof WP_Post ? $post : get_post();
		if ( ! $post || $post->ID === self::$paid_post ) {
			return $content;
		}
		$price = self::price_of( $post );
		if ( null === $price ) {
			return $content;
		}
		$preview = self::preview_of( $post );
		$notice  = sprintf(
			/* translators: 1: price, 2: URL */
			esc_html__( 'Paid content: %1$s USDC per request for AI agents. Request %2$s with an x402 client to read it.', 'p2flux-agent-paywall' ),
			esc_html( $price ),
			esc_url( get_permalink( $post ) )
		);
		return ( null !== $preview && '' !== $preview['summary'] ) ? esc_html( $preview['summary'] ) . ' ' . $notice : $notice;
	}

	/**
	 * Take payment for one resource.
	 *
	 * @param string $price     Price.
	 * @param string $url       Resource URL.
	 * @param int    $post_id   Post, 0 for a route.
	 * @param string $mime_type What the resource is.
	 * @return array{ok: bool, paid?: bool, status?: int, headers?: array, body?: array} paid: settled now (not
	 *                                                                                    served free during an outage).
	 */
	public static function charge( $price, $url, $post_id, $mime_type ) {
		$settings = P2Flux_AP_Settings::get();
		$header   = self::payment_header();
		if ( false === $header ) {
			return self::required( $settings, $price, $url, $mime_type, $post_id, 'invalid_payload' );
		}

		// Used here before: answered without asking P2Flux, which would refuse it - a payment settles once.
		$key  = null === $header ? '' : 'p2flux_ap_used_' . hash( 'sha256', $header );
		$used = '' === $key ? false : get_transient( $key );
		if ( is_array( $used ) && '' !== $used['asked'] && self::asked_for( $post_id ) === $used['asked'] && time() - (int) $used['at'] < self::AGAIN_SECONDS ) {
			// What this very payment bought: the agent may have lost the answer. Nothing is charged, logged or granted again.
			if ( '' !== $used['response'] ) {
				header( 'PAYMENT-RESPONSE: ' . $used['response'] );
			}
			return array( 'ok' => true );
		}
		if ( false === $used && '' !== $key ) {
			$used = get_transient( $key . '_x' );
		}
		// A prepaid one goes to P2Flux again: its refusal carries the balance the agent needs to go on.
		if ( false !== $used && empty( $used['prepaid'] ) ) {
			return self::do_not_pay_again( $settings, 'invalid_transaction_state', is_array( $used ) ? $used['tx'] : '' );
		}
		// An answer without a body must not cost anything: the price only, and the payment stays good for a GET.
		if ( null === $header || self::$bodyless || in_array( $_SERVER['REQUEST_METHOD'] ?? '', array( 'HEAD', 'OPTIONS' ), true ) ) {
			return self::required( $settings, $price, $url, $mime_type, $post_id, null );
		}
		/* Every header costs a call to P2Flux, and P2Flux limits those per site. A flood of junk headers
		 * from one address must not use the site's allowance up for everyone: it is answered 402 here. */
		if ( self::redeems_exhausted() ) {
			return self::do_not_pay_again( $settings, 'rate_limited' );
		}

		$answer = P2Flux_AP_Client::redeem( $settings['wallet'], $price, $header, $url, $settings['environment'] );
		if ( is_wp_error( $answer ) ) {
			/* Only P2Flux being unreachable or failing is "unavailable" (and may be served free, if the
			 * owner chose so). A refusal - a rate limit above all - is an answer: 402 again, never free,
			 * and never a 503 for every honest agent because one address sent junk. */
			if ( 'p2flux_ap_refused' === $answer->get_error_code() ) {
				$status = (int) ( ( (array) $answer->get_error_data() )['status'] ?? 0 );
				return 429 === $status ? self::do_not_pay_again( $settings, 'rate_limited' ) : self::required( $settings, $price, $url, $mime_type, $post_id, 'payment_refused' );
			}
			return self::unavailable( $settings );
		}
		// Headers from P2Flux go to the agent as they are: only if they are what they must be, base64.
		foreach ( array( 'payment_response', 'payment_required' ) as $field ) {
			if ( isset( $answer[ $field ] ) && ! self::is_header_value( $answer[ $field ] ) ) {
				unset( $answer[ $field ] );
			}
		}

		// Paid on the network of this site's mode, or not paid for here. A live site whose API address
		// was pointed elsewhere must never hand real content out for test money.
		if ( ! empty( $answer['paid'] ) && P2Flux_AP_Client::network( $settings['environment'] ) !== ( $answer['network'] ?? '' ) ) {
			return self::unavailable( $settings );
		}
		if ( ! empty( $answer['paid'] ) ) {
			$scheme = isset( $answer['scheme'] ) ? (string) $answer['scheme'] : 'exact';
			// A prepaid request has no transaction of its own: its receipt identifies it.
			$id = 'batch-settlement' === $scheme ? (string) ( $answer['receipt'] ?? '' ) : (string) ( $answer['transaction'] ?? '' );
			set_transient(
				$key,
				array(
					'asked'    => self::asked_for( $post_id ),
					'at'       => time(),
					'prepaid'  => 'batch-settlement' === $scheme,
					'tx'       => 'batch-settlement' === $scheme ? '' : $id,
					'response' => (string) ( $answer['payment_response'] ?? '' ),
				),
				self::USED_TTL
			);
			$agent = P2Flux_AP_Botauth::verified_agent();
			P2Flux_AP_Log::insert( $post_id, $url, P2Flux_AP_Rules::units( $price ), (string) ( $answer['payer'] ?? '' ), $id, (string) ( $answer['network'] ?? '' ), $scheme, $agent );
			if ( ! empty( $answer['payment_response'] ) ) {
				header( 'PAYMENT-RESPONSE: ' . $answer['payment_response'] );
			}
			/**
			 * A payment settled and the response is about to be served.
			 *
			 * For membership plugins: grant what this payment bought (and send the agent an access
			 * token in a response header) before the content is rendered.
			 *
			 * @param array $payment {
			 *     @type string $price   Price paid, e.g. "0.05".
			 *     @type int    $units   The same in USDC base units.
			 *     @type string $url     The resource.
			 *     @type int    $post_id The post, 0 for a route.
			 *     @type string $payer   The paying wallet address.
			 *     @type string $tx      Transaction hash, or the prepaid receipt.
			 *     @type string $network CAIP-2 network, e.g. "eip155:8453".
			 *     @type string $scheme  "exact" or "batch-settlement".
			 *     @type string $agent   The agent's verified Web Bot Auth host, or "".
			 * }
			 */
			do_action(
				'p2flux_ap_paid',
				array(
					'price'   => $price,
					'units'   => P2Flux_AP_Rules::units( $price ),
					'url'     => $url,
					'post_id' => (int) $post_id,
					'payer'   => (string) ( $answer['payer'] ?? '' ),
					'tx'      => $id,
					'network' => (string) ( $answer['network'] ?? '' ),
					'scheme'  => $scheme,
					'agent'   => (string) $agent,
				)
			);
			return array(
				'ok'   => true,
				'paid' => true,
			);
		}
		// The agent took its unused prepaid balance back: the receipt, no content.
		if ( ! empty( $answer['refunded'] ) && ! empty( $answer['payment_response'] ) && is_string( $answer['payment_response'] ) ) {
			return array(
				'ok'      => false,
				'status'  => 200,
				'headers' => array( 'PAYMENT-RESPONSE' => $answer['payment_response'] ),
				'body'    => array( 'refunded' => true ),
			);
		}
		$reason = isset( $answer['reason'] ) ? (string) $answer['reason'] : 'payment_refused';
		$tx     = isset( $answer['transaction'] ) && is_string( $answer['transaction'] ) ? $answer['transaction'] : '';
		if ( 'invalid_transaction_state' === $reason ) {
			// Beside the record of the purchase, never over it: a copy of the payment can be refused while the first is served.
			set_transient( $key . '_x', array( 'tx' => $tx ), self::USED_TTL );
		}
		// Settled before, on its way, or not known: asking for another payment here would charge the agent twice.
		if ( in_array( $reason, array( 'invalid_transaction_state', 'settlement_pending', 'unexpected_settle_error', 'paid_outside_facilitator', 'invalid_exact_evm_nonce_already_used' ), true ) && empty( $answer['payment_required'] ) && empty( $answer['nothing_sent'] ) ) {
			return self::do_not_pay_again( $settings, $reason, $tx );
		}
		// A prepaid refusal carries its own 402: the channel state the agent resynchronises to.
		if ( ! empty( $answer['payment_required'] ) && is_string( $answer['payment_required'] ) ) {
			return self::forwarded( $answer['payment_required'], $reason );
		}
		return self::required( $settings, $price, $url, $mime_type, $post_id, $reason );
	}

	/**
	 * What a request reads, for opening exactly that again: the post and the address as it was sent, byte for byte -
	 * two addresses that look alike once cleaned can show two records. '' when it cannot be opened again: a route (each
	 * answer is a purchase), a POST, and a site where a membership plugin decides what a payment opens.
	 *
	 * @param int $post_id Post, 0 for a route.
	 * @return string
	 */
	private static function asked_for( $post_id ) {
		// Compared only, never shown or stored as it is.
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! $post_id || '' === $uri || ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', array( 'GET', 'HEAD' ), true ) || has_filter( 'p2flux_ap_price' ) || has_action( 'p2flux_ap_paid' ) ) {
			return '';
		}
		return hash( 'sha256', $post_id . '|' . $uri );
	}

	/**
	 * The answer to a payment that did settle, or may have: what is known about it, and no new offer.
	 *
	 * @param array  $settings Settings.
	 * @param string $reason   One of the reasons below.
	 * @param string $tx       The transaction, when P2Flux named it.
	 * @return array
	 */
	private static function do_not_pay_again( array $settings, $reason, $tx = '' ) {
		$known    = array(
			'invalid_transaction_state' => array( 409, 0, 'This payment was already used. Nothing more was charged. Look at its transaction before you pay again.' ),
			'invalid_exact_evm_nonce_already_used' => array( 409, 0, 'This payment authorization was already used. Nothing more was charged. Look at it on the chain before you pay again.' ),
			'settlement_pending'        => array( 409, 5, 'This payment was sent and is not confirmed yet. Send the same payment again in a few seconds; do not sign a new one.' ),
			'paid_outside_facilitator'  => array( 409, 0, 'This payment reached the seller outside P2Flux, so it cannot open the page here. Do not pay again; contact the site.' ),
			'unexpected_settle_error'   => array( 409, 10, 'It is not known yet whether this payment settled. Send the same payment again; do not sign a new one.' ),
			'rate_limited'              => array( 429, 60, 'Too many payments at once: this one was not looked at. Send the same payment again in a minute; do not sign a new one.' ),
		);
		$tx       = 1 === preg_match( '/^0x[0-9a-fA-F]{64}$/', (string) $tx ) ? (string) $tx : '';
		$network  = P2Flux_AP_Client::network( $settings['environment'] );
		$response = array(
			'success'     => false,
			'errorReason' => $reason,
			'transaction' => $tx,
			'network'     => $network,
		);
		return array(
			'ok'      => false,
			'status'  => $known[ $reason ][0],
			'headers' => array( 'PAYMENT-RESPONSE' => base64_encode( wp_json_encode( $response ) ) ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the x402 header format.
				+ ( $known[ $reason ][1] ? array( 'Retry-After' => (string) $known[ $reason ][1] ) : array() ),
			'body'    => array(
				'error'       => $reason,
				'message'     => $known[ $reason ][2],
				'transaction' => $tx,
				'network'     => $network,
			),
		);
	}

	/**
	 * A value that may be sent as an x402 header: base64, of a sane size.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_header_value( $value ) {
		return is_string( $value ) && strlen( $value ) <= 16384 && 1 === preg_match( '/^[A-Za-z0-9+\/]+={0,2}$/', $value );
	}

	/**
	 * A 402 exactly as P2Flux wrote it.
	 *
	 * @param string $header PAYMENT-REQUIRED header value.
	 * @param string $reason Why the payment was refused.
	 * @return array
	 */
	private static function forwarded( $header, $reason ) {
		$body = json_decode( (string) base64_decode( $header, true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the x402 header format.
		return array(
			'ok'      => false,
			'status'  => 402,
			'headers' => array( 'PAYMENT-REQUIRED' => $header ),
			'body'    => is_array( $body ) ? $body : array( 'error' => $reason ),
		);
	}

	/**
	 * HTTP 402 with what to pay.
	 *
	 * @param array       $settings  Settings.
	 * @param string      $price     Price.
	 * @param string      $url       Resource.
	 * @param string      $mime_type Mime type.
	 * @param string|null $error     Why an earlier payment was not accepted.
	 * @return array
	 */
	private static function required( array $settings, $price, $url, $mime_type, $post_id, $error ) {
		$accepts = P2Flux_AP_Client::challenge( $settings['wallet'], $price, $settings['environment'] );
		if ( is_wp_error( $accepts ) ) {
			return self::unavailable( $settings );
		}
		if ( 'yes' !== $settings['prepaid'] ) {
			$accepts = array_values( array_filter( $accepts, static fn( $a ) => is_array( $a ) && 'batch-settlement' !== ( $a['scheme'] ?? '' ) ) );
		}
		$required = array(
			'x402Version' => 2,
			'resource'    => array(
				'url'         => $url,
				'description' => get_bloginfo( 'name' ),
				'mimeType'    => $mime_type,
			),
			'accepts'     => $accepts,
		);
		/**
		 * Filter the payment requirement (HTTP 402) before it is sent.
		 *
		 * For membership plugins: say in resource.description what the payment buys. Do not change
		 * "accepts": it is what P2Flux settles.
		 *
		 * @param array  $required The x402 PaymentRequired object.
		 * @param string $price    Price.
		 * @param string $url      Resource.
		 */
		$filtered = apply_filters( 'p2flux_ap_requirement', $required, $price, $url );
		if ( is_array( $filtered ) && isset( $filtered['resource'] ) && is_array( $filtered['resource'] ) ) {
			$required['resource'] = array_map( 'strval', array_intersect_key( $filtered['resource'], $required['resource'] ) ) + $required['resource'];
		}
		/* The owner's preview: the title says what the payment buys, the summary helps the agent choose.
		 * Set after the filter - a membership plugin's description wins over the title. */
		$preview = $post_id ? self::preview_of( get_post( (int) $post_id ) ) : null;
		if ( null !== $preview && get_bloginfo( 'name' ) === $required['resource']['description'] && '' !== $preview['title'] ) {
			$required['resource']['description'] = $preview['title'];
		}
		// The pass is offered where it opens something: posts and routes, not paid files or the pass itself.
		$pass = self::pass_offer();
		if ( null !== $pass && ( $url === $pass['url'] || 'attachment' === get_post_type( (int) $post_id ) ) ) {
			$pass = null;
		}
		if ( null !== $error ) {
			$required = array(
				'x402Version' => 2,
				'error'       => $error,
			) + $required;
		}
		return array(
			'ok'      => false,
			'status'  => 402,
			'headers' => array( 'PAYMENT-REQUIRED' => base64_encode( wp_json_encode( $required ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the x402 header format.
			// The summary goes in the body only: the header stays small for every proxy (a long one fails as 502).
			'body'    => $required + ( null !== $preview ? array( 'preview' => $preview ) : array() ) + ( null !== $pass ? array( 'pass' => $pass ) : array() ),
		);
	}

	/**
	 * P2Flux cannot be reached: the owner's choice.
	 *
	 * @param array $settings Settings.
	 * @return array
	 */
	/** Redeem calls one client address may cause per minute; above it the header is answered 402 locally. */
	const REDEEMS_PER_MINUTE = 60;

	/**
	 * Whether this client address has caused its allowance of redeem calls this minute (and count this one).
	 *
	 * @return bool
	 */
	private static function redeems_exhausted() {
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$bucket = 'p2flux_ap_rate_' . hash( 'sha256', $ip . '|' . gmdate( 'YmdHi' ) );
		$n      = (int) get_transient( $bucket );
		if ( $n >= self::REDEEMS_PER_MINUTE ) {
			return true;
		}
		set_transient( $bucket, $n + 1, 2 * MINUTE_IN_SECONDS );
		return false;
	}

	private static function unavailable( array $settings ) {
		if ( 'free' === $settings['api_down'] ) {
			return array( 'ok' => true );
		}
		return array(
			'ok'      => false,
			'status'  => 503,
			'headers' => array( 'Retry-After' => '60' ),
			'body'    => array(
				'error'   => 'payment_service_unavailable',
				'message' => 'If you sent a payment, it may have settled. Send the same payment again in a minute; do not sign a new one.',
			),
		);
	}

	/**
	 * The key site passes are signed with: a random key of its own, made on first use, so a change of
	 * the WordPress salts does not end passes, and the owner can end them without logging anyone out.
	 *
	 * @return string
	 */
	private static function pass_key() {
		$key = get_option( P2Flux_AP_Settings::PASS_KEY_OPTION );
		if ( ! is_string( $key ) || strlen( $key ) < 64 ) {
			/* Of two first requests at once, the key stored first wins and both use it: add_option would
			 * overwrite (ON DUPLICATE KEY UPDATE), so INSERT IGNORE, then read what the database holds. */
			global $wpdb;
			$name = P2Flux_AP_Settings::PASS_KEY_OPTION;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, bin2hex( random_bytes( 32 ) ), 'off' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$key = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
			wp_cache_delete( $name, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		return $key;
	}

	/**
	 * Whether the request carries a valid site pass of this site (posts and routes are then free).
	 *
	 * @return bool
	 */
	public static function has_pass() {
		if ( null === self::$pass ) {
			self::$pass = false;
			foreach ( self::access_tokens() as $token ) {
				if ( null !== P2Flux_AP_Rules::pass_expires( $token, self::pass_key(), time() ) ) {
					self::$pass = true;
					break;
				}
			}
		}
		return self::$pass;
	}

	/**
	 * The site pass offer, or null when the owner offers none.
	 *
	 * @return array{url: string, price: string, days: int}|null
	 */
	public static function pass_offer() {
		$s = P2Flux_AP_Settings::get();
		if ( '' === $s['pass_price'] || null === P2Flux_AP_Rules::normalise_price( $s['pass_price'] ) ) {
			return null;
		}
		return array(
			'url'   => home_url( '/.well-known/x402/pass' ),
			'price' => $s['pass_price'],
			'days'  => (int) $s['pass_days'],
		);
	}

	/**
	 * Sell a site pass: paid like a page, answered with the token (P2Flux-Access-Token) and its expiry.
	 *
	 * @return never
	 */
	public static function sell_pass() {
		P2Flux_AP_Cache::no_store();
		$offer = self::pass_offer();
		if ( null === $offer ) {
			self::send( array( 'status' => 404, 'headers' => array(), 'body' => array( 'error' => 'no_site_pass' ) ) );
		}
		/* The same payment again: the agent lost the answer (a dropped connection, a timeout). It paid,
		 * so it gets the pass it bought again - not a 402 for a payment that already settled. */
		$header = self::payment_header();
		$sold   = is_string( $header ) ? 'p2flux_ap_pass_' . hash( 'sha256', $header ) : '';
		$pass   = '' !== $sold ? get_transient( $sold ) : false;
		if ( ! is_array( $pass ) || ! isset( $pass['token'], $pass['expires'] ) ) {
			$decision = self::charge( $offer['price'], $offer['url'], 0, 'application/json' );
			if ( true !== $decision['ok'] ) {
				self::send( $decision );
			}
			// A pass is sold only for a payment that settled: never given away while P2Flux is down.
			if ( empty( $decision['paid'] ) ) {
				self::send( self::unavailable( array( 'api_down' => 'refuse' ) ) );
			}
			$expires = time() + DAY_IN_SECONDS * $offer['days'];
			$pass    = array(
				'token'   => P2Flux_AP_Rules::pass_token( $expires, self::pass_key(), random_bytes( 4 ) ),
				'expires' => $expires,
			);
			set_transient( $sold, $pass, DAY_IN_SECONDS );
		}
		$token = (string) $pass['token'];
		$until = gmdate( 'Y-m-d\TH:i:s\Z', (int) $pass['expires'] );
		header( 'P2Flux-Access-Token: ' . $token );
		header( 'P2Flux-Access-Expires: ' . $until );
		status_header( 200 );
		header( 'Content-Type: application/json; charset=utf-8' );
		echo wp_json_encode(
			array(
				'access_until' => $until,
				'note'         => 'Send this token in the P2Flux-Access-Token header to read every paid post and route of this site until then.',
			)
		);
		exit;
	}

	/**
	 * Tests only: forget what this request decided.
	 *
	 * @return void
	 */
	public static function reset() {
		self::$agent     = null;
		self::$bodyless  = false;
		self::$pass      = null;
		self::$paid_post = 0;
	}
}
