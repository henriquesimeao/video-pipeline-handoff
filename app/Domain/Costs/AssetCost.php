<?php

declare(strict_types=1);

namespace App\Domain\Costs;

use App\Models\Asset;

/**
 * The `cost_ledger` rows of the generation behind an asset, as each part stores them in `assets.meta` (T14d L7, for
 * the render's cost summary in T14c):
 *
 * - scene audio: `cost_ledger_id` (one id, null when reused or not recorded yet);
 * - scene images: `cost_ledger_ids` (list: image, text/thinking and input tokens, decision 88), or the single
 *   `cost_ledger_id` of images created before decision 88;
 * - music: `ledger_id` (one id, null when reused or not recorded yet).
 *
 * Other assets (alignment, captions…) have no cost of their own: empty list. Ids only; the rows are not loaded.
 */
final class AssetCost
{
    /**
     * @return list<string>
     */
    public static function ledgerIds(Asset $asset): array
    {
        $meta = $asset->getAttribute('meta');

        if (! is_array($meta)) {
            return [];
        }

        $candidates = is_array($meta['cost_ledger_ids'] ?? null) ? array_values($meta['cost_ledger_ids']) : [];
        $candidates[] = $meta['cost_ledger_id'] ?? null;
        $candidates[] = $meta['ledger_id'] ?? null;

        $ids = [];
        foreach ($candidates as $id) {
            if (is_string($id) && $id !== '' && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
