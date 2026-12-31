<?php

/**
 * Keepiq Folder Controller
 *
 * Authenticated API controller for Folder CRUD: listing, creating, renaming
 * and moving (update), the children endpoint used by the resolution dialog,
 * and the three-mode deletion protocol.
 *
 * @category Controller
 * @package  OCA\Keepiq\Controller
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Controller;

use OCA\Keepiq\Service\FolderEdit;
use OCA\Keepiq\Service\FolderUpdate;
use OCA\Keepiq\Service\NewFolder;
use InvalidArgumentException;
use Throwable;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Exception\ConflictException;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\FolderServiceInterface;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Authenticated API controller for Folder CRUD.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The create and update
 *   inputs travel as NewFolder and FolderUpdate value objects, which add
 *   couplings but no dependency.
 */
class FolderController extends OCSController {
	/**
	 * Constructor for FolderController.
	 *
	 * @param IRequest $request The request object
	 * @param FolderServiceInterface $folderService The folder service
	 * @param IUserSession $userSession The user session
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private FolderServiceInterface $folderService,
		private IUserSession $userSession,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Resolve the current user's UID or return null.
	 *
	 * @return string|null
	 */
	private function uid(): ?string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return null;
		}

		return $user->getUID();
	}//end uid()

	/**
	 * Collect the presentation-attribute changes carried by the request.
	 *
	 * Only keys PRESENT in the raw request body are returned: a
	 * key-present-with-null CLEARS the stored value while an absent key
	 * leaves it untouched — the distinction the typed method arguments
	 * cannot make, since both read as null.
	 *
	 * @param string|null $customIcon The custom icon key from the body
	 * @param string|null $customColor The custom color key from the body
	 *
	 * @return array<string,string|null>
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-folder-management
	 */
	private function attributeChanges(?string $customIcon, ?string $customColor): array {
		$requestParams = $this->request->getParams();
		$changes = [];
		if (array_key_exists('customIcon', $requestParams) === true) {
			$changes['customIcon'] = $customIcon;
		}

		if (array_key_exists('customColor', $requestParams) === true) {
			$changes['customColor'] = $customColor;
		}

		return $changes;
	}//end attributeChanges()

	/**
	 * Apply an update request's mutations in order and return the folder.
	 *
	 * Each part is optional and independent: a rename, a move, and a
	 * presentation-attribute change can arrive together or not at all. When
	 * nothing mutated, the owned folder is loaded so the response still
	 * carries its current state.
	 *
	 * @param FolderUpdate $update The folder, the user and the requested changes
	 *
	 * @return Folder
	 *
	 * @throws NotFoundException When the folder or target does not exist
	 * @throws ForbiddenException When the folder or target is not owned
	 * @throws ConflictException When a sibling name collides
	 * @throws InvalidArgumentException When a name or attribute key is invalid
	 *
	 * @spec openspec/changes/implement-secrets/tasks.md#task-4.3
	 */
	private function applyUpdates(FolderUpdate $update): Folder {
		$folder = null;
		if ($update->edit->name !== null) {
			$folder = $this->folderService->rename($update->folderId, $update->edit->name, $update->userId);
		}

		if ($update->edit->move === true) {
			$folder = $this->folderService->move($update->folderId, $update->edit->parentId, $update->userId);
		}

		if ($update->edit->attributeChanges !== []) {
			$folder = $this->folderService->updateAttributes($update->folderId, $update->edit->attributeChanges, $update->userId);
		}

		if ($folder === null) {
			return $this->folderService->getOwned($update->folderId, $update->userId);
		}

		return $folder;
	}//end applyUpdates()

	/**
	 * List the folders owned by the current user.
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-secrets/tasks.md#task-4.3
	 */
	#[NoAdminRequired]
	public function index(): JSONResponse {
		$userId = $this->uid();
		if ($userId === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$folders = $this->folderService->listForUser($userId);

		return new JSONResponse(
			data: array_map(static fn ($folder) => $folder->jsonSerialize(), $folders)
		);
	}//end index()

	/**
	 * Create a folder.
	 *
	 * @param string $name The folder name (no slashes)
	 * @param string|null $parentId The parent folder ID (null = root)
	 * @param string|null $customIcon Optional custom icon key
	 * @param string|null $customColor Optional custom color key
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400 403 404 409
	 *
	 * @spec openspec/changes/implement-secrets/tasks.md#task-4.3
	 */
	#[NoAdminRequired]
	public function create(string $name, ?string $parentId = null, ?string $customIcon = null, ?string $customColor = null): JSONResponse {
		$userId = $this->uid();
		if ($userId === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		return $this->respondWith(
			action: fn () => $this->folderService->create(
				folder: new NewFolder(name: $name, parentId: $parentId, customIcon: $customIcon, customColor: $customColor),
				userId: $userId
			),
			status: Http::STATUS_CREATED
		);
	}//end create()

	/**
	 * Update a folder — rename, move, and/or update presentation attributes.
	 *
	 * The customIcon/customColor attributes apply only when their KEY is
	 * present in the request body (an explicit null CLEARS the value), so a
	 * rename/move call that does not mention them can never accidentally
	 * wipe a customization.
	 *
	 * @param string $id The folder ID
	 * @param string|null $name The new name (null = no rename)
	 * @param string|null $parentId The new parent (when moving)
	 * @param bool $move Whether parentId is a move instruction
	 * @param string|null $customIcon The new custom icon key (null clears; only applied when the key is present)
	 * @param string|null $customColor The new custom color key (null clears; only applied when the key is present)
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400 403 404 409
	 *
	 * @spec openspec/changes/implement-secrets/tasks.md#task-4.3
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) The move flag distinguishes a
	 *   re-parent-to-root (parentId null) request from a plain rename where
	 *   parentId is simply absent.
	 */
	#[NoAdminRequired]
	public function update(
		string $id,
		?string $name = null,
		?string $parentId = null,
		bool $move = false,
		?string $customIcon = null,
		?string $customColor = null,
	): JSONResponse {
		return $this->asUser(
			act: fn (string $userId) => $this->respondWith(
				action: fn () => $this->applyUpdates(
					update: $this->updateOf(id: $id, userId: $userId, name: $name, parentId: $parentId, move: $move, attributes: [$customIcon, $customColor])
				),
				status: Http::STATUS_OK
			)
		);
	}//end update()

	/**
	 * Run a folder action and answer with the folder it returns, or with the refusal it throws.
	 *
	 * @param callable():object $action The action; returns a serialisable folder
	 * @param int               $status The status of a successful answer
	 *
	 * @return JSONResponse
	 */
	private function respondWith(callable $action, int $status): JSONResponse {
		try {
			$folder = $action();
		} catch (NotFoundException | ForbiddenException | ConflictException | InvalidArgumentException $e) {
			return $this->refusal(error: $e);
		}

		return new JSONResponse(data: $folder->jsonSerialize(), statusCode: $status);
	}//end respondWith()

	/**
	 * Run an action for the signed-in user, or answer 401 when there is none.
	 *
	 * @param callable(string):JSONResponse $act The action, given the user id
	 *
	 * @return JSONResponse
	 */
	private function asUser(callable $act): JSONResponse {
		$userId = $this->uid();
		if ($userId === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		return $act($userId);
	}//end asUser()

	/**
	 * The update a request describes.
	 *
	 * @param string                    $id         The folder ID
	 * @param string                    $userId     The acting user
	 * @param string|null               $name       The new name (null = no rename)
	 * @param string|null               $parentId   The new parent (when moving)
	 * @param bool                      $move       Whether parentId is a move instruction
	 * @param array{0:?string,1:?string} $attributes The custom icon and the custom color
	 *
	 * @return FolderUpdate
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) The move flag distinguishes a re-parent-to-root request from a rename.
	 */
	private function updateOf(string $id, string $userId, ?string $name, ?string $parentId, bool $move, array $attributes): FolderUpdate {
		return new FolderUpdate(
			folderId: $id,
			userId: $userId,
			edit: new FolderEdit(
				name: $name,
				parentId: $parentId,
				move: $move,
				attributeChanges: $this->attributeChanges(customIcon: $attributes[0], customColor: $attributes[1])
			)
		);
	}//end updateOf()

	/**
	 * List a folder's children for the resolution dialog.
	 *
	 * @param string $id The folder ID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-secrets/tasks.md#task-4.3
	 */
	#[NoAdminRequired]
	public function children(string $id): JSONResponse {
		$userId = $this->uid();
		if ($userId === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$children = $this->folderService->getChildren($id, $userId);
		} catch (NotFoundException $e) {
			return new JSONResponse(data: ['message' => $e->getMessage()], statusCode: Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new JSONResponse(data: ['message' => $e->getMessage()], statusCode: Http::STATUS_FORBIDDEN);
		}

		return new JSONResponse(data: $children);
	}//end children()

	/**
	 * Delete a folder with the appropriate cascade/resolution protocol.
	 *
	 * @param string $id The folder ID
	 * @param string|null $cascade The shorthand cascade mode (delete/move)
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400 403 404 409
	 *
	 * @spec openspec/changes/implement-secrets/tasks.md#task-4.3
	 */
	#[NoAdminRequired]
	public function destroy(string $id, ?string $cascade = null): JSONResponse {
		$userId = $this->uid();
		if ($userId === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		// The resolution plan, when present, arrives in the JSON body.
		$resolution = null;
		$subfolders = $this->request->getParam('subfolders');
		if ($subfolders !== null) {
			$resolution = [
				'subfolders' => $subfolders,
				'directSecrets' => $this->request->getParam('directSecrets', 'move'),
			];
		}

		try {
			$this->folderService->delete($id, $cascade, $resolution, $userId);
		} catch (NotFoundException | ForbiddenException | ConflictException | InvalidArgumentException $e) {
			return $this->refusal(error: $e);
		}

		return new JSONResponse(data: ['status' => 'deleted']);
	}//end destroy()

	/**
	 * Map a folder refusal to its status: not found, forbidden, conflict or bad request.
	 *
	 * @param Throwable $error The refusal
	 *
	 * @return JSONResponse
	 */
	private function refusal(Throwable $error): JSONResponse {
		$status = match (true) {
			$error instanceof NotFoundException => Http::STATUS_NOT_FOUND,
			$error instanceof ForbiddenException => Http::STATUS_FORBIDDEN,
			$error instanceof ConflictException => Http::STATUS_CONFLICT,
			default => Http::STATUS_BAD_REQUEST,
		};

		return new JSONResponse(data: ['message' => $error->getMessage()], statusCode: $status);
	}//end refusal()
}
