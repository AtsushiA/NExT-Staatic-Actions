<?php

declare(strict_types=1);

namespace NExT\StaaticActions\Action;

use NExT\StaaticActions\Admin\Settings;
use NExT\StaaticActions\Logging\DebugLogger;
use NExT\StaaticActions\Support\PlaceholderTemplate;
use NExT\StaaticActions\Support\PublicationPayload;

final class WebhookAction {

	/** @var Settings */
	private $settings;

	/** @var DebugLogger */
	private $logger;

	public function __construct( Settings $settings, DebugLogger $logger ) {
		$this->settings = $settings;
		$this->logger   = $logger;
	}

	public function registerHooks(): void {
		add_action( 'next_staatic_actions_publish_succeeded', array( $this, 'handleSucceeded' ) );
		add_action( 'next_staatic_actions_publish_failed', array( $this, 'handleFailed' ) );
	}

	public function handleSucceeded( array $context ): void {
		$settings = $this->settings->get();
		if ( $settings['webhook_enabled_success'] ) {
			$this->send( $settings, $context );
		}
	}

	public function handleFailed( array $context ): void {
		$settings = $this->settings->get();
		if ( $settings['webhook_enabled_failure'] ) {
			$this->send( $settings, $context );
		}
	}

	/**
	 * Sends using the current saved settings regardless of the
	 * success/failure enable toggles, so the configuration can be
	 * verified from the admin UI before turning it on.
	 */
	public function sendTest(): array {
		return $this->send( $this->settings->get(), PublicationPayload::sample() );
	}

	private function send( array $settings, array $context ): array {
		$url = PlaceholderTemplate::render( $settings['webhook_url'], $context );
		if ( $url === '' ) {
			$message = 'Webhook skipped: URL is not configured.';
			$this->logger->log( $message );

			return array(
				'success' => false,
				'message' => $message,
			);
		}

		$headers = $this->parseHeaders( $settings['webhook_headers'], $context );
		$body    = trim( $settings['webhook_body'] ) !== ''
			? PlaceholderTemplate::render( $settings['webhook_body'], $context )
			: wp_json_encode( $context );
		if ( ! isset( $headers['Content-Type'] ) ) {
			$headers['Content-Type'] = 'application/json';
		}

		// wp_safe_remote_request() rejects loopback, private, and other
		// non-public hosts (and redirects to them), so the webhook URL
		// setting cannot be used to reach internal services.
		$response = wp_safe_remote_request(
			$url,
			array(
				'method'  => $settings['webhook_method'],
				'headers' => $headers,
				'body'    => $body,
				'timeout' => 10,
			)
		);

		if ( is_wp_error( $response ) ) {
			$message = sprintf( 'Webhook request failed: %s', $response->get_error_message() );
			$this->logger->log( $message );

			return array(
				'success' => false,
				'message' => $message,
			);
		}

		$statusCode = wp_remote_retrieve_response_code( $response );
		$message    = sprintf( 'Webhook request sent to %s (status %d)', $this->redactUrl( $url ), $statusCode );
		$this->logger->log( $message );

		return array(
			'success' => $statusCode >= 200 && $statusCode < 300,
			'message' => $message,
		);
	}

	/**
	 * Reduces a URL to scheme://host[:port] for logs and messages.
	 * Incoming-webhook URLs (Slack, Discord, ...) carry their secret token
	 * in the path or query, which must not reach the PHP error log.
	 */
	private function redactUrl( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '[invalid URL]';
		}

		$scheme = isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '';
		$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';

		return $scheme . $parts['host'] . $port;
	}

	private function parseHeaders( string $raw, array $context ): array {
		$headers = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
			$line = trim( $line );
			if ( $line === '' || strpos( $line, ':' ) === false ) {
				continue;
			}
			[$name, $value]           = explode( ':', $line, 2 );
			$headers[ trim( $name ) ] = PlaceholderTemplate::render( trim( $value ), $context );
		}

		return $headers;
	}
}
