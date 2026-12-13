<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Brain;

use OCA\Mcp\Modules\Brain\BrainIndex;
use OCA\Mcp\Modules\Brain\BrainScope;
use PHPUnit\Framework\TestCase;

final class BrainScopeTest extends TestCase {
	public function testSegmentBoundaryAndExclusions(): void {
		$scope = new BrainScope('/Projects/Alpha/', ['/Projects/Alpha/Archive']);
		self::assertSame('/Projects/Alpha', $scope->path());
		self::assertTrue($scope->includes('/Projects/Alpha/Notes/a.md'));
		self::assertTrue($scope->includes('/Projects/Alpha/Archive2/a.md'));
		self::assertFalse($scope->includes('/Projects/Alphabet/a.md'));
		self::assertFalse($scope->includes('/Projects/Alpha/Archive/a.md'));
		self::assertFalse($scope->includes('/Projects/Alpha/.hidden/a.md'));
		self::assertFalse($scope->includes('/Projects/Alpha/../Beta/a.md'));
		self::assertFalse($scope->includes('/Projects/Alpha//Notes/a.md'));
	}

	public function testCannotWidenScopeThroughExclusions(): void {
		$this->expectException(\InvalidArgumentException::class);
		new BrainScope('/Projects/Alpha', ['/Projects/Beta']);
	}

	public function testRejectsRelativeAndTraversal(): void {
		foreach (['Projects/Alpha', '/Projects/../Alpha', '/Projects/./Alpha', "/Projects/\0Alpha", '/Projects\\Alpha'] as $path) {
			try {
				new BrainScope($path);
				self::fail('Invalid path accepted.');
			} catch (\InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}

	public function testIndexFreshnessRequiresAllMetadata(): void {
		$file = ['stamp' => 'etag~50', 'name' => 'a.md', 'mtime' => 10, 'size' => 20];
		$record = ['etag' => 'etag~50', 'name' => 'a.md', 'mtime' => '10', 'size' => '20'];
		self::assertTrue(BrainIndex::current($file, $record));
		foreach (['etag' => 'old', 'name' => 'secret.md', 'mtime' => '9', 'size' => '19'] as $key => $wrong) {
			self::assertFalse(BrainIndex::current($file, array_replace($record, [$key => $wrong])));
		}
	}
}
