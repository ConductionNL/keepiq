<?php

/**
 * Keepiq SIEM payload formats
 *
 * @category Service
 * @package  OCA\Keepiq\Service\Siem
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service\Siem;

/**
 * The vendor formats a queued audit payload is sent in: a CEF line for a cef
 * syslog sink, a Splunk HEC event and a Sentinel row. One place the
 * transport reaches them through.
 *
 * @spec openspec/specs/siem-vendor-connectors/spec.md#requirement-cef-formatting-over-syslog
 */
final class PayloadFormats {

	/**
	 * The payload as a CEF line.
	 *
	 * @param array<string,mixed> $payload    The decoded payload
	 * @param string              $appVersion The Keepiq version CEF names
	 *
	 * @return string
	 *
	 * @spec openspec/specs/siem-vendor-connectors/spec.md#requirement-cef-formatting-over-syslog
	 */
	public function cef(array $payload, string $appVersion): string {
		return (new CefFormatter())->format(payload: $payload, appVersion: $appVersion);
	}//end cef()

	/**
	 * The payload as a Splunk HTTP Event Collector event.
	 *
	 * @param array<string,mixed> $payload The decoded payload
	 * @param string              $host    The host the event names
	 * @param array<string,mixed> $options The sink's connector options
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/siem-vendor-connectors/spec.md#requirement-splunk-http-event-collector-delivery
	 */
	public function splunk(array $payload, string $host, array $options): array {
		return (new SplunkHecFormatter())->format(payload: $payload, host: $host, options: $options);
	}//end splunk()

	/**
	 * The payload as one Sentinel Logs Ingestion row.
	 *
	 * @param array<string,mixed> $payload The decoded payload
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/siem-vendor-connectors/spec.md#requirement-microsoft-sentinel-delivery-through-the-logs-ingestion-api
	 */
	public function sentinelRow(array $payload): array {
		return (new SentinelRowFormatter())->format(payload: $payload);
	}//end sentinelRow()
}//end class
