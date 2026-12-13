<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Brain;

use OCA\CompanyBrain\Service\Settings;
use OCA\CompanyBrain\Service\TextReader;
use OCA\CompanyBrain\Service\Visibility;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\ActorRoot;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\Storage\ISharedStorage;
use OCP\IConfig;
use OCP\IUserSession;
use OCP\Security\RateLimiting\ILimiter;
use OCP\Security\RateLimiting\IRateLimitExceededException;

/** Internal, request-local admission. Not registered as a tool until native integration tests pass. */
final class BrainCorpus {
	private const MAX_NODES = 20000;
	private const MAX_SECONDS = 20;

	public function __construct(
		private ActorRoot $actorRoot,
		private FilesAccessGuard $guard,
		private GrantPolicy $grants,
		private GuestRestrictions $guests,
		private IAppManager $apps,
		private IUserSession $session,
		private IRootFolder $roots,
		private IConfig $config,
		private ILimiter $limiter,
	) {}

	/** Admit before constructing Company Brain classes, which may not exist. */
	public function admit(string $actor): void {
		$user = $this->session->getUser();
		if ($user === null || $actor === '' || $user->getUID() !== $actor
			|| !$this->grants->granted($actor, 'files', 'read')
			|| !$this->guests->allowsApp($actor, 'files')
			|| !$this->guests->allowsApp($actor, 'companybrain')
			|| !$this->apps->isEnabledForUser('companybrain', $user)
			|| (string)$this->apps->getAppVersion('companybrain') !== '0.6.0') {
			throw new ToolFailure('Company Brain is unavailable.');
		}
		try {
			// Separate native programmatic budget; do not bypass the app's expensive-query limits.
			$this->limiter->registerUserRequest('mcp.companybrain.scoped', 20, 60, $user);
		} catch (IRateLimitExceededException) {
			throw new ToolFailure('Company Brain request limit reached; try again later.');
		}
		$this->guard->clearCache();
		$this->guard->assertScopeReadable();
	}

	/** @return array<int,array<string,mixed>> current eligible and fully admitted files */
	public function collect(string $actor, BrainScope $scope): array {
		$start = hrtime(true);
		$root = $this->actorRoot->get($actor);
		$settings = new Settings($this->config);
		$reader = new TextReader();
		$visibility = new Visibility($this->roots);
		$excluded = $settings->excluded();
		$off = $settings->offTypes();
		$cfg = $settings->all();
		try {
			$folder = $scope->path() === '/' ? $root : $root->get(ltrim($scope->path(), '/'));
			if (!$folder instanceof Folder || !$folder->isReadable() || !$this->guard->isVisible($folder)
				|| $this->relative($root, $folder) !== $scope->path()
				|| !$this->chain($root, $folder, $excluded)) {
				throw new ToolFailure(ToolFailure::NOT_FOUND);
			}
		} catch (PolicyUnavailable $e) { throw $e; }
		catch (\Throwable) { throw new ToolFailure(ToolFailure::NOT_FOUND); }
		$stack = [[$folder, 0]];
		$out = [];
		$seen = [];
		$visited = 0;
		while ($stack !== []) {
			[$dir, $depth] = array_pop($stack);
			$key = $dir->getPath();
			if (isset($seen[$key]) || $depth > 128) {
				throw new ToolFailure('Folder traversal cannot be verified; select a narrower folder.');
			}
			$seen[$key] = true;
			$this->budget($start, ++$visited);
			foreach ($dir->getDirectoryListing() as $node) {
				$this->budget($start, ++$visited);
				$path = $this->relative($root, $node);
				if ($path === null || !$scope->includes($path)
					|| !$this->guard->isVisible($node) || !$node->isReadable()) {
					continue;
				}
				if ($node instanceof Folder) {
					if ($this->chain($root, $node, $excluded)) {
						$stack[] = [$node, $depth + 1];
					}
					continue;
				}
				if (!$node instanceof File) {
					continue;
				}
				$id = (int)$node->getId();
				if ($id < 1 || isset($out[$id])) {
					continue;
				}
				$file = $this->file($actor, $root, $scope, $id, $visibility, $excluded);
				if ($file === null) {
					continue;
				}
				$cap = (int)$cfg['max_mb'] > 0 ? (int)$cfg['max_mb'] * 1048576 : $reader->maxBytes($file['name']);
				if (in_array(strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)), $off, true)
					|| !$reader->supports($file['name'], $file['mime']) || $file['size'] > $cap) {
					continue;
				}
				$file['stamp'] = substr($file['etag'], 0, 50) . '~5' . $settings->epoch();
				$out[$id] = $file;
			}
		}
		ksort($out);
		return $out;
	}

	/** Re-resolve the whole authorized population before publishing aggregates or snippets. */
	public function revalidate(string $actor, BrainScope $scope, array $before): void {
		$this->guard->clearCache();
		$this->guard->assertScopeReadable();
		if ($this->collect($actor, $scope) !== $before) {
			throw new ToolFailure('The scoped files changed during retrieval; repeat the query.');
		}
	}

	private function budget(int $start, int $visited): void {
		if ($visited > self::MAX_NODES || hrtime(true) - $start > self::MAX_SECONDS * 1000000000) {
			throw new ToolFailure('Folder traversal exceeded its budget; select a narrower folder.');
		}
	}

	private function relative(Folder $root, Node $node): ?string {
		$base = $root->getPath();
		$path = $node->getPath();
		if ($path === $base) {
			return '/';
		}
		return str_starts_with($path, $base . '/') ? substr($path, strlen($base)) : null;
	}

	/**
	 * Current actor or canonical owner ancestry; no path or name from this check is returned.
	 * In addition to Company Brain's native guard, fail closed on unresolved ancestry/share attributes.
	 */
	private function chain(Folder $root, Node $node, array $excluded): bool {
		try {
			$seen = [];
			for ($depth = 0; $depth < 128; $depth++) {
				$path = $this->relative($root, $node);
				if ($path === null || isset($seen[$path])) return false;
				$seen[$path] = true;
				if ($node instanceof Folder && $node->nodeExists('.nobrain')) return false;
				if ($path !== '/') {
					$name = mb_strtolower($node->getName());
					if ($name === '' || str_starts_with($name, '.')) return false;
					if ($node instanceof Folder) {
						foreach ($excluded as $pattern) {
							if ($pattern === $name || (str_contains($pattern, '*') && fnmatch($pattern, $name))) return false;
						}
					}
					$storage = $node->getStorage();
					if ($storage->instanceOfStorage(ISharedStorage::class)) {
						$share = $storage->getShare();
						$attributes = $share->getAttributes();
						if ($attributes !== null && $attributes->getAttribute('permissions', 'download') === false) return false;
					}
				}
				if ($path === '/') return true;
				$node = $node->getParent();
			}
		} catch (\Throwable) { return false; }
		return false;
	}

	/** All current aliases must pass both policies and the requested scope. */
	private function file(string $actor, Folder $root, BrainScope $scope, int $id, Visibility $visibility, array $excluded): ?array {
		try {
			$aliases = $root->getById($id);
			if ($aliases === [] || count($aliases) > 50) return null;
			$choices = [];
			foreach ($aliases as $node) {
				if (!$node instanceof File || (int)$node->getId() !== $id
					|| !$node->isReadable() || !$this->guard->isVisible($node)
					|| !$visibility->mayShow($node, $actor) || !$this->chain($root, $node, $excluded)) return null;
				$path = $this->relative($root, $node);
				if ($path === null || !$scope->includes($path)) return null;
				$owner = $node->getOwner()?->getUID();
				if (!is_string($owner) || $owner === '') return null;
				if ($owner !== $actor) {
					// Owner metadata only. Require a verifiable local origin; unsupported mounts are omitted.
					$ownerRoot = $this->roots->getUserFolder($owner);
					$origins = $ownerRoot->getById($id);
					if ($origins === [] || count($origins) > 50) return null;
					foreach ($origins as $origin) {
						if (!$origin instanceof File || (int)$origin->getId() !== $id
							|| !$this->chain($ownerRoot, $origin, $excluded)
							|| $origin->isEncrypted() || $origin->getName() !== $node->getName()) return null;
					}
				}
				$etag = (string)$node->getEtag();
				if ($etag === '' || strlen($etag) > 50) return null; // no weak truncated ETag admission
				$choices[$path] = [
					'file_id' => $id, 'name' => $node->getName(), 'path' => $path,
					'mtime' => $node->getMTime(), 'size' => $node->getSize(),
					'mime' => $node->getMimeType(), 'etag' => $etag,
				];
			}
			ksort($choices, SORT_STRING);
			$first = reset($choices);
			foreach ($choices as $choice) {
				foreach (['name', 'mtime', 'size', 'mime', 'etag'] as $field) {
					if ($choice[$field] !== $first[$field]) return null;
				}
			}
			return $first;
		} catch (PolicyUnavailable $e) { throw $e; }
		catch (\Throwable) { return null; }
	}
}
