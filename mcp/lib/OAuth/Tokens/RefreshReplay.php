<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 George Ellenburg
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\OAuth\Tokens;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\OAuth\Storage\OAuthStore;
use OCP\AppFramework\Utility\ITimeFactory;

/** Revoke only the still-live lineage of a replayed, spent public refresh token. */
final class RefreshReplay {
	/** @param array<string,mixed>|null $spent */
	public static function check(?array $spent, string $hash, string $clientId, OAuthStore $store, ITimeFactory $time, PolicyWriter $writer): void {
		if ($spent === null || $spent['client_id'] !== $clientId || (int)$spent['expires_at'] < $time->getTime()) {
			return;
		}
		$uid = (string)$spent['user_id'];
		try {
			$writer->runCredential($uid, fn () => null, function ($snapshot, array $state, array $generations) use ($hash, $clientId, $uid, $store, $time): bool {
				$spent = $store->findSpent($hash);
				if ($spent !== null && $spent['client_id'] === $clientId && (int)$spent['expires_at'] >= $time->getTime()
					&& \OCA\Mcp\OAuth\Storage\CredentialGeneration::live($spent, $generations, $state['auth_epoch'])) {
					$store->deleteForOwnerAndClient($uid, $clientId);
				}
				return false;
			});
		} catch (\InvalidArgumentException|\UnexpectedValueException $e) {
			throw new PolicyUnavailable('Invalid credential owner', previous: $e);
		}
	}
}
