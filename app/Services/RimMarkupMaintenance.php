<?php
declare(strict_types=1);
namespace App\Services;
/** Shared legacy rim table is permanently read-only from the Trade portal. */
final class RimMarkupMaintenance
{
    public static function enabled(): bool { return false; }
    public static function mayEdit(array $actor): bool { return false; }
}
