<?php
// Opaque random identifiers stored only in the authenticated session.
function trade_issue_token(string $kind, array $data, int $ttl): string {
    $id = bin2hex(random_bytes(16));
    $_SESSION['trade_tokens'][$kind][$id] = ['owner' => $_SESSION['username'], 'expires' => time() + $ttl, 'data' => $data];
    return $id;
}
function trade_prune_tokens(string $kind, int $keep): void {
    $items = $_SESSION['trade_tokens'][$kind] ?? [];
    $items = array_filter($items, static fn($v) => $v['expires'] > time() && $v['owner'] === $_SESSION['username']);
    $_SESSION['trade_tokens'][$kind] = array_slice($items, -$keep, null, true);
}
function trade_resolve_token(string $kind, $id): ?array {
    if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/D', $id)) return null;
    $item = $_SESSION['trade_tokens'][$kind][$id] ?? null;
    if (!$item || $item['expires'] <= time() || $item['owner'] !== $_SESSION['username']) return null;
    return $item['data'];
}
