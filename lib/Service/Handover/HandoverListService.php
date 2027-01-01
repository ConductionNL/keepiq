<?php

/**
 * Keepiq HandoverListService
 *
 * @category Service
 * @package  OCA\Keepiq\Service\Handover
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

namespace OCA\Keepiq\Service\Handover;

use DateInterval;
use DateTime;
use DateTimeInterface;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Db\RotationRequestMapper;
use OCA\Keepiq\Exception\HandoverException;
use Throwable;

/**
 * The staff list "Overdrachten aan klanten": every handover item in the audit
 * retention window with the action its status allows, tabs with counts,
 * search, filters on client and type, paging, what waits on staff, the key
 * figures over 90 days and a CSV export without any value.
 *
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-see-every-handover-item-with-the-action-its-status-allows-req-hst-006
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The staff list joins handovers, items, rotation requests, expiry and the item log into
 *   one view.
 */
class HandoverListService {
	/**
	 * Tab => statuses.
	 *
	 * @var array<string, array<int, string>>
	 */
	public const TABS = [
		'all' => HandoverStatus::ALL,
		'unconfirmed' => [HandoverStatus::SHOWN],
		'rotation' => [HandoverStatus::ROTATION_REQUESTED],
		'expired' => [HandoverStatus::EXPIRED],
		'done' => [HandoverStatus::CONFIRMED, HandoverStatus::REVOKED],
	];

	/**
	 * Status => the one action staff get.
	 *
	 * @var array<string, string>
	 */
	public const ACTIONS = [
		HandoverStatus::SENT => 'revoke',
		HandoverStatus::SHOWN => 'remind',
		HandoverStatus::EXPIRED => 'resend',
		HandoverStatus::ROTATION_REQUESTED => 'handle',
		HandoverStatus::CONFIRMED => 'details',
		HandoverStatus::REVOKED => 'details',
	];

	private const WINDOW_DAYS = 365;

	/**
	 * The header of the handover log CSV.
	 *
	 * @var array<int, string>
	 */
	private const CSV_COLUMNS = [
		'item',
		'type',
		'client',
		'environment',
		'recipients',
		'sent_at',
		'sent_by',
		'status',
		'shown_by',
		'shown_at',
		'confirmed_by',
		'confirmed_at',
		'expires_at',
	];
	/**
	 * The row key behind each CSV column, in the order of CSV_COLUMNS, and whether its text is escaped against formula injection.
	 */
	private const CSV_FIELDS = [
		'label' => true,
		'type' => false,
		'clientOrganisationName' => true,
		'environmentLabel' => true,
		'recipients' => true,
		'sentAt' => false,
		'sentByName' => true,
		'status' => false,
		'revealedByName' => true,
		'revealedAt' => false,
		'confirmedByName' => true,
		'confirmedAt' => false,
		'expiresAt' => false,
	];
	private const FIGURE_DAYS = 90;

	/**
	 * Constructor.
	 *
	 * @param HandoverMapper        $handovers The handover mapper
	 * @param HandoverItemMapper    $items     The item mapper
	 * @param RotationRequestMapper $requests  The rotation request mapper
	 * @param HandoverExpiry        $expiry    Ends expired items at access
	 * @param HandoverLog           $log       The item log, as the client reads it
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private HandoverMapper $handovers,
		private HandoverItemMapper $items,
		private RotationRequestMapper $requests,
		private HandoverExpiry $expiry,
		private HandoverLog $log,
	) {
	}//end __construct()

	/**
	 * One item for staff: its row and the same log lines the client reads.
	 *
	 * @param string $itemId The item id
	 *
	 * @return array<string, mixed>
	 *
	 * @throws HandoverException 404 when the item does not exist
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-and-client-read-the-same-item-log-req-hst-005
	 */
	public function detail(string $itemId): array {
		$this->expiry->expireDue(now: new DateTime());
		try {
			$item     = $this->items->findById(id: $itemId);
			$handover = $this->handovers->findById(id: $item->getHandoverId());
		} catch (Throwable) {
			throw new HandoverException(message: 'Not found', check: 'item');
		}

		$open = $this->requests->findOpenByItemIds(itemIds: [$itemId]);

		return [
			'item' => $this->row(item: $item, handover: $handover, requestId: (($open[0] ?? null)?->getId())),
			'log' => $this->log->lines(item: $item, handover: $handover),
		];
	}//end detail()

	/**
	 * One page of the list with counts, waiting work and key figures.
	 *
	 * @param array<string, mixed> $query tab, search, client, type, page, limit
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-narrow-the-list-by-tab-search-and-filters-req-hst-006b
	 */
	public function page(array $query): array {
		$now  = new DateTime();
		$rows = $this->rows(now: $now);
		$tab  = (string)($query['tab'] ?? 'all');
		if (isset(self::TABS[$tab]) === false) {
			$tab = 'all';
		}

		$filtered = $this->filter(rows: $rows, query: $query);
		$counts   = [];
		foreach (self::TABS as $name => $statuses) {
			$counts[$name] = count(array_filter($filtered, static fn (array $r): bool => in_array($r['status'], $statuses, true)));
		}

		$inTab = array_values(array_filter($filtered, static fn (array $r): bool => in_array($r['status'], self::TABS[$tab], true)));
		$limit = max(1, min(100, (int)($query['limit'] ?? 8)));
		$page  = max(1, (int)($query['page'] ?? 1));

		return [
			'results' => array_slice($inTab, (($page - 1) * $limit), $limit),
			'total' => count($inTab),
			'page' => $page,
			'limit' => $limit,
			'counts' => $counts,
			'clients' => $this->clients(rows: $rows),
			'waiting' => $this->waiting(rows: $rows),
			'figures' => $this->figures(rows: $rows, now: $now),
		];
	}//end page()

	/**
	 * The handover log as CSV rows: labels, names, statuses and times only.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-key-figures-cover-the-last-90-days-req-hst-007
	 */
	public function csv(): string {
		$out = fopen('php://temp', 'r+');
		fputcsv($out, self::CSV_COLUMNS, ',', '"', '\\');
		foreach ($this->rows(now: new DateTime()) as $row) {
			fputcsv($out, $this->csvRow(row: $row), ',', '"', '\\');
		}

		rewind($out);
		$csv = (string)stream_get_contents($out);
		fclose($out);

		return $csv;
	}//end csv()

	/**
	 * One handover item as the fields of a CSV row, in the order of CSV_COLUMNS.
	 *
	 * @param array<string, mixed> $row The item row.
	 *
	 * @return array<int, mixed> The fields.
	 */
	private function csvRow(array $row): array {
		$fields = [];
		foreach (self::CSV_FIELDS as $key => $escape) {
			$value = $row[$key];
			if (is_array($value) === true) {
				$value = implode(', ', $value);
			}

			if ($escape === true) {
				$value = $this->safe(value: (string)$value);
			}

			$fields[] = $value;
		}

		return $fields;
	}//end csvRow()

	/**
	 * Every item row in the window, newest first.
	 *
	 * @param DateTime $now The current time
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function rows(DateTime $now): array {
		$this->expiry->expireDue(now: $now);
		$since     = (clone $now)->sub(new DateInterval('P' . self::WINDOW_DAYS . 'D'));
		$handovers = [];
		foreach ($this->handovers->findCreatedSince(since: $since) as $handover) {
			$handovers[$handover->getId()] = $handover;
		}

		$items    = $this->items->findByHandoverIds(handoverIds: array_keys($handovers));
		$requests = [];
		foreach ($this->requests->findOpenByItemIds(itemIds: array_map(static fn (HandoverItem $i): string => $i->getId(), $items)) as $request) {
			$requests[$request->getItemId()] = $request->getId();
		}

		$rows = [];
		foreach ($items as $item) {
			$rows[] = $this->row(item: $item, handover: $handovers[$item->getHandoverId()], requestId: ($requests[$item->getId()] ?? null));
		}

		return $rows;
	}//end rows()

	/**
	 * One staff row.
	 *
	 * @param HandoverItem $item      The item
	 * @param Handover     $handover  Its handover
	 * @param string|null  $requestId Its open rotation request
	 *
	 * @return array<string, mixed>
	 */
	private function row(HandoverItem $item, Handover $handover, ?string $requestId): array {
		return ($this->rowIdentity(item: $item, handover: $handover) + $this->rowTimeline(item: $item) + [
			'sentAt' => $this->iso(moment: $handover->getCreatedAt()),
			'sentByName' => $handover->getCreatedByName(),
			'confirmationRequired' => $handover->getConfirmationRequired(),
			'rotationRequestId' => $requestId,
		]);
	}//end row()

	/**
	 * The ids, labels and client of a staff row.
	 *
	 * @param HandoverItem $item     The item
	 * @param Handover     $handover Its handover
	 *
	 * @return array<string, mixed>
	 */
	private function rowIdentity(HandoverItem $item, Handover $handover): array {
		return [
			'itemId' => $item->getId(),
			'handoverId' => $handover->getId(),
			'secretId' => $item->getSecretId(),
			'label' => $item->getLabel(),
			'type' => $item->getType(),
			'status' => $item->getStatus(),
			'action' => self::ACTIONS[$item->getStatus()],
			'actions' => [self::ACTIONS[$item->getStatus()]],
		] + $this->handoverIdentity(handover: $handover);
	}//end rowIdentity()

	/**
	 * The client, environment and recipients of a staff row's handover.
	 *
	 * @param Handover $handover The handover
	 *
	 * @return array<string, mixed>
	 */
	private function handoverIdentity(Handover $handover): array {
		return [
			'clientOrganisationId' => $handover->getClientOrganisationId(),
			'clientOrganisationName' => $handover->getClientOrganisationName(),
			'environmentRef' => $handover->getEnvironmentRef(),
			'environmentLabel' => $handover->getEnvironmentLabel(),
			'recipients' => array_map(static fn (mixed $r): string => (string)($r['name'] ?? ''), $handover->getRecipientsList()),
		];
	}//end handoverIdentity()

	/**
	 * The dates and reasons of a staff row's item.
	 *
	 * @param HandoverItem $item The item
	 *
	 * @return array<string, mixed>
	 */
	private function rowTimeline(HandoverItem $item): array {
		return [
			'expiresAt' => $this->iso(moment: $item->getExpiresAt()),
			'revealedByName' => $item->getRevealedByName(),
			'revealedAt' => $this->iso(moment: $item->getRevealedAt()),
			'confirmedByName' => $item->getConfirmedByName(),
			'confirmedAt' => $this->iso(moment: $item->getConfirmedAt()),
			'revokedAt' => $this->iso(moment: $item->getRevokedAt()),
			'revokeReason' => $item->getRevokeReason(),
			'expireReason' => $item->getExpireReason(),
			'remindedAt' => $this->iso(moment: $item->getRemindedAt()),
			'staffRemindedAt' => $this->iso(moment: $item->getStaffRemindedAt()),
			'replacedAt' => $this->iso(moment: $item->getReplacedAt()),
		];
	}//end rowTimeline()

	/**
	 * Search and the client and type filters.
	 *
	 * @param array<int, array<string, mixed>> $rows  The rows
	 * @param array<string, mixed>             $query The query
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function filter(array $rows, array $query): array {
		$query += ['search' => '', 'client' => '', 'type' => ''];
		$wanted = ['client' => (string)$query['client'], 'type' => (string)$query['type']];
		$search = mb_strtolower(trim((string)$query['search']));

		return array_values(
			array_filter(
				$rows,
				static fn (array $row): bool => self::isSelected(row: $row, wanted: $wanted) === true && self::isFound(row: $row, search: $search) === true
			)
		);
	}//end filter()

	/**
	 * Whether a row belongs to the chosen client and type; an empty choice selects every row.
	 *
	 * @param array<string, mixed>                $row    The row
	 * @param array{client: string, type: string} $wanted The chosen client and type
	 *
	 * @return bool
	 */
	private static function isSelected(array $row, array $wanted): bool {
		return ($wanted['client'] === '' || $row['clientOrganisationId'] === $wanted['client'])
			&& ($wanted['type'] === '' || $row['type'] === $wanted['type']);
	}//end isSelected()

	/**
	 * Whether a row's label, client name or environment contains the search text; an empty search finds every row.
	 *
	 * @param array<string, mixed> $row    The row
	 * @param string               $search The lowercased search text
	 *
	 * @return bool
	 */
	private static function isFound(array $row, string $search): bool {
		$haystack = mb_strtolower($row['label'] . ' ' . $row['clientOrganisationName'] . ' ' . $row['environmentLabel']);

		return $search === '' || str_contains($haystack, $search) === true;
	}//end isFound()

	/**
	 * The distinct clients, for the filter.
	 *
	 * @param array<int, array<string, mixed>> $rows The rows
	 *
	 * @return array<int, array{id: string, name: string}>
	 */
	private function clients(array $rows): array {
		$clients = [];
		foreach ($rows as $row) {
			$clients[$row['clientOrganisationId']] = ['id' => $row['clientOrganisationId'], 'name' => $row['clientOrganisationName']];
		}

		return array_values($clients);
	}//end clients()

	/**
	 * What waits on staff: open rotation requests and expired items.
	 *
	 * @param array<int, array<string, mixed>> $rows The rows
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-see-what-waits-on-them-today-req-hst-006c
	 */
	private function waiting(array $rows): array {
		$waiting = [];
		foreach ($rows as $row) {
			if ($row['status'] === HandoverStatus::ROTATION_REQUESTED || $row['status'] === HandoverStatus::EXPIRED) {
				$waiting[] = [
					'kind' => $row['status'],
					'itemId' => $row['itemId'],
					'rotationRequestId' => $row['rotationRequestId'],
					'label' => $row['label'],
					'clientOrganisationName' => $row['clientOrganisationName'],
				];
			}
		}

		return array_slice($waiting, 0, 10);
	}//end waiting()

	/**
	 * Key figures over the last 90 days: per status, clients, and the median
	 * from sent to confirmed over confirmed items only.
	 *
	 * @param array<int, array<string, mixed>> $rows The rows
	 * @param DateTime                         $now  The current time
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-key-figures-cover-the-last-90-days-req-hst-007
	 */
	private function figures(array $rows, DateTime $now): array {
		$since   = (clone $now)->sub(new DateInterval('P' . self::FIGURE_DAYS . 'D'))->format(DateTimeInterface::ATOM);
		$recent  = array_filter($rows, static fn (array $r): bool => (string)$r['sentAt'] >= $since);
		$status  = array_fill_keys(HandoverStatus::ALL, 0);
		$clients = [];
		$spans   = [];
		foreach ($recent as $row) {
			$status[$row['status']]++;
			$clients[$row['clientOrganisationId']] = true;
			if ($row['confirmedAt'] !== null) {
				$spans[] = (strtotime((string)$row['confirmedAt']) - strtotime((string)$row['sentAt']));
			}
		}

		return ['statuses' => $status, 'clients' => count($clients), 'medianSecondsToConfirm' => $this->median(values: $spans)];
	}//end figures()

	/**
	 * The median of a list of integers, or null when empty.
	 *
	 * @param array<int, int> $values The values
	 *
	 * @return integer|null
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-key-figures-cover-the-last-90-days-req-hst-007
	 */
	public function median(array $values): ?int {
		if ($values === []) {
			return null;
		}

		sort($values);
		$count  = count($values);
		$middle = intdiv($count, 2);
		if (($count % 2) === 1) {
			return $values[$middle];
		}

		return intdiv(($values[($middle - 1)] + $values[$middle]), 2);
	}//end median()

	/**
	 * Neutralise a leading formula character for spreadsheets.
	 *
	 * @param string $value The cell
	 *
	 * @return string
	 */
	private function safe(string $value): string {
		if ($value !== '' && in_array($value[0], ['=', '+', '-', '@'], true) === true) {
			return "'" . $value;
		}

		return $value;
	}//end safe()

	/**
	 * ISO 8601 or null.
	 *
	 * @param DateTimeInterface|null $moment The moment
	 *
	 * @return string|null
	 */
	private function iso(?DateTimeInterface $moment): ?string {
		return $moment?->format(DateTimeInterface::ATOM);
	}//end iso()
}//end class
