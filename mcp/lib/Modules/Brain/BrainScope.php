<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Brain;

use InvalidArgumentException;

/** Actor-relative scope. Never use stored index paths to make this decision. */
final class BrainScope {
	private readonly string $path;
	/** @var list<string> */
	private readonly array $exclude;

	/** @param list<string> $exclude absolute actor-relative descendant paths */
	public function __construct(string $path, array $exclude = []) {
		$this->path = self::normalize($path);
		if (count($exclude) > 32) {
			throw new InvalidArgumentException('Too many excluded paths.');
		}
		$normalized = [];
		foreach ($exclude as $item) {
			if (!is_string($item)) {
				throw new InvalidArgumentException('Invalid excluded path.');
			}
			$item = self::normalize($item);
			if ($item === $this->path || !self::within($this->path, $item)) {
				throw new InvalidArgumentException('Exclusions must be strict descendants of the selected folder.');
			}
			$normalized[] = $item;
		}
		$this->exclude = array_values(array_unique($normalized));
	}

	public function path(): string {
		return $this->path;
	}

	public static function normalize(string $path): string {
		if ($path === '' || $path[0] !== '/' || strlen($path) > 4096
			|| preg_match('/[\x00-\x1f\x7f]/', $path) === 1 || str_contains($path, '\\')) {
			throw new InvalidArgumentException('Provide an absolute actor-relative path.');
		}
		$parts = explode('/', trim($path, '/'));
		if ($parts === ['']) {
			return '/';
		}
		foreach ($parts as $part) {
			if ($part === '' || $part === '.' || $part === '..' || str_starts_with($part, '.')) {
				throw new InvalidArgumentException('Invalid or hidden path segment.');
			}
		}
		return '/' . implode('/', $parts);
	}

	public static function within(string $parent, string $child): bool {
		return $parent === '/' || $parent === $child || str_starts_with($child, $parent . '/');
	}

	/** Only current, canonical actor-relative paths. Invalid or hidden names fail closed. */
	public function includes(string $path): bool {
		try {
			$path = self::normalize($path);
		} catch (InvalidArgumentException) {
			return false;
		}
		if (!self::within($this->path, $path)) {
			return false;
		}
		foreach ($this->exclude as $excluded) {
			if (self::within($excluded, $path)) {
				return false;
			}
		}
		return true;
	}
}
