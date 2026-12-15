<?php

/**
 * Keepiq LinkShareContactsRequestedEvent
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Event
 * @package  OCA\Keepiq\Event\LinkShare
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

namespace OCA\Keepiq\Event\LinkShare;

use OCA\Keepiq\Event\Handover\ClientDirectoryRequestedEvent;

/**
 * Which contact persons match this search text? Asked by the "Deel via link
 * met een klant" dialog, answered by the app that keeps contact persons
 * (pipelinq) with rows `{name, email, phone?, organisation?}`, read as the
 * requesting user so no contact reaches the sender that they could not open
 * themselves. Nobody answering reads as no rows; the dialog then takes a name
 * and an e-mail address as text.
 *
 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md#requirement-the-sender-picks-the-recipient-from-the-contact-persons-req-kss-009
 */
class LinkShareContactsRequestedEvent extends ClientDirectoryRequestedEvent {
	/**
	 * Constructor.
	 *
	 * @param string $requestingUid The signed-in user who searches
	 * @param string $search        The search text (name, e-mail or organisation)
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private string $requestingUid,
		private string $search,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * The user whose rights the answer must respect.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md#requirement-the-sender-picks-the-recipient-from-the-contact-persons-req-kss-009
	 */
	public function getRequestingUid(): string {
		return $this->requestingUid;
	}//end getRequestingUid()

	/**
	 * The search text.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md#requirement-the-sender-picks-the-recipient-from-the-contact-persons-req-kss-009
	 */
	public function getSearch(): string {
		return $this->search;
	}//end getSearch()

	/**
	 * A contact row needs a name and a valid e-mail address (the link goes
	 * there); phone and organisation are optional text.
	 *
	 * @param array<mixed> $row The row as answered
	 *
	 * @return array<string, mixed>|null
	 */
	protected function acceptRow(array $row): ?array {
		$name  = $this->text(row: $row, key: 'name');
		$email = $this->text(row: $row, key: 'email');
		if ($name === null || $email === null || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
			return null;
		}

		return [
			'name' => $name,
			'email' => $email,
			'phone' => $this->text(row: $row, key: 'phone'),
			'organisation' => $this->text(row: $row, key: 'organisation'),
		];
	}//end acceptRow()
}//end class
