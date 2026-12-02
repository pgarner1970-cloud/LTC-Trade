<?php
// Legacy tyre search address: preserve existing bookmarks and links.
// The active shared tyre search is smart-search.php.
$query = $_SERVER['QUERY_STRING'] ?? '';
$target = 'smart-search.php' . ($query !== '' ? '?' . $query : '');
header('Location: ' . $target, true, 302);
exit;
