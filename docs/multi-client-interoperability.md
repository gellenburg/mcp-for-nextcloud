<!-- SPDX-FileCopyrightText: 2026 George Ellenburg
     SPDX-License-Identifier: AGPL-3.0-or-later -->
# Multi-client interoperability (1.4.3 candidate)

This development branch preserves the verified deployed 1.4.1 fork and adds optional confidential static OAuth clients. Existing public client IDs, grant checks, PKCE, exact redirect URIs and refresh rotation are unchanged. A client with a configured secret uses persistent refresh as described by Google's OAuth guide (https://developers.google.com/connected-apps/mcp/oauth). The secret digest resides in the authoritative OAuth client table; ordinary edits preserve it. Secret rotation, deletion, disabling and redirect withdrawal revoke that client's credentials using the existing policy transaction.

## Configure once after validated upgrade

1. Back up the Nextcloud app, database and configuration. Install the exact tested AppDrop artifact; run the native app upgrade so migration adds the nullable secret digest. Review the app's admin grants and keep current existing connections intact.
2. For Claude, use the published identity (default claude.ai CIMD host) and the existing MCP endpoint. If manually provisioned confidential credentials are needed, use the procedure below.
3. For Gemini web custom apps, enable Developer Mode. Add a self-hosted client under Nextcloud Administration > MCP > OAuth clients with a dedicated name and the exact callback URI supplied by Gemini. Generate the secret locally using `openssl rand -hex 32`; enter it once in the confidential client secret field. Copy the generated client ID. Configure the exact MCP URL and client ID/secret in Gemini's Additional settings. Use scope mcp if requested. The server advertises client_secret_post. Some Nextcloud installations intercept nonempty HTTP Basic before the app: use POST-body authentication. Confirm authorization, and validate renewal after expiry.
4. For Open WebUI use OAuth 2.1 (Static) with a separately provisioned client and exact callback from the UI. For local Gemini CLI, enable the existing native client and configure its fixed public ID and loopback callback. Use the administrator-managed local client rather than sharing ChatGPT's credentials.
5. Verify tools/list, a disposable read and write, incorrect secret rejection, refresh, client-specific revocation, and simultaneous use of the existing ChatGPT connection. Check tools against each account's configured grants. Roll back using the saved app and database if the upgrade fails; do not downgrade code alone while confidential clients are enabled.

Live verification of the actual client applications is a release gate. No real secrets belong in Git, Redmine or chat.
