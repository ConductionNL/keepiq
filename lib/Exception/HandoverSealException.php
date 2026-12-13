<?php

/**
 * Keepiq Handover Seal Exception
 *
 * @category Exception
 * @package  OCA\Keepiq\Exception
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

namespace OCA\Keepiq\Exception;

use RuntimeException;

/**
 * A handover item could not be wrapped or opened. The reason is one of the
 * REASON_* codes and never carries key material or plaintext.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
 */
final class HandoverSealException extends RuntimeException {

	/**
	 * The input was not a 256-bit key, a 96-bit nonce or a GCM ciphertext.
	 */
	public const REASON_MALFORMED = 'malformed';

	/**
	 * The payload is over the 16 KiB limit.
	 */
	public const REASON_TOO_LARGE = 'too_large';

	/**
	 * ICrypto could not unwrap the content key (for example a changed instance secret).
	 */
	public const REASON_KEY_UNAVAILABLE = 'key_unavailable';

	/**
	 * AES-GCM refused the ciphertext: wrong key, nonce, tag or additional data.
	 */
	public const REASON_OPEN_FAILED = 'open_failed';

	/**
	 * Constructor.
	 *
	 * @param string $reason One of the REASON_* codes.
	 */
	public function __construct(public readonly string $reason) {
		parent::__construct(message: 'Handover item could not be sealed or opened: '.$reason);
	}//end __construct()
}//end class
