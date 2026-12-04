<?php

namespace App\Services\Game;

use App\Game\BalanceSchema;
use App\Game\BalanceSettings;
use App\Models\AdminAction;
use App\Models\BalanceVersion;
use App\Models\Enemy;
use App\Models\Item;
use App\Models\User;
use Database\Seeders\ContentSeeder;
use Illuminate\Support\Facades\DB;

/** Editing, publishing and reverting balance versions, and reseeding content to match. */
class BalanceAdminService
{
    public function draft(): ?BalanceVersion
    {
        return BalanceVersion::where('status', BalanceVersion::DRAFT)->latest('id')->first();
    }

    /** Everything the balance editor shows. */
    public function view(): array
    {
        $live = BalanceSettings::live();
        $draft = $this->draft();
        $defaults = BalanceSettings::values([]);

        return [
            'groups' => BalanceSchema::groups(),
            'rarities' => BalanceSchema::RARITIES,
            'defaults' => $defaults,
            'live' => BalanceSettings::values($live['overrides']),
            'live_id' => $live['id'],
            'draft' => $draft ? BalanceSettings::values($draft->overrides) : null,
            'draft_updated_at' => $draft?->updated_at,
            'versions' => BalanceVersion::with('author:id,name')->where('status', BalanceVersion::PUBLISHED)->latest('id')->limit(50)->get()
                ->map(fn (BalanceVersion $v) => [
                    'id' => $v->id, 'note' => $v->note, 'by' => $v->author?->name, 'published_at' => $v->published_at,
                    'changes' => count($v->overrides), 'live' => $v->id === $live['id'],
                ]),
        ];
    }

    public function saveDraft(User $admin, array $values): BalanceVersion
    {
        return $this->writeDraft($admin, BalanceSettings::clean($values));
    }

    public function discardDraft(): void
    {
        BalanceVersion::where('status', BalanceVersion::DRAFT)->delete();
    }

    /** Publishes the draft as the new live version. */
    public function publish(User $admin, ?string $note): BalanceVersion
    {
        $before = BalanceSettings::live()['overrides'];
        $draft = DB::transaction(function () use ($admin, $note) {
            $draft = BalanceVersion::where('status', BalanceVersion::DRAFT)->lockForUpdate()->first() ?? abort(422, 'There is no draft to publish.');
            $draft->update(['status' => BalanceVersion::PUBLISHED, 'note' => $note, 'created_by' => $admin->id, 'published_at' => now()]);

            return $draft;
        });
        BalanceSettings::forget();
        BalanceSettings::boot();
        AdminAction::create(['admin_id' => $admin->id, 'target_id' => null, 'action' => 'balance_publish', 'details' => [
            'version' => $draft->id, 'note' => $note, 'changed' => $this->changedPaths($before, $draft->overrides),
        ]]);

        return $draft;
    }

    /** Starts a draft from an earlier version (publish it to revert). */
    public function restore(User $admin, BalanceVersion $version): BalanceVersion
    {
        return $this->writeDraft($admin, $version->overrides);
    }

    /** Locks the draft row, so a publish at the same moment can't have its version overwritten. */
    private function writeDraft(User $admin, array $overrides): BalanceVersion
    {
        return DB::transaction(function () use ($admin, $overrides) {
            $draft = BalanceVersion::where('status', BalanceVersion::DRAFT)->lockForUpdate()->first() ?? new BalanceVersion(['status' => BalanceVersion::DRAFT]);
            $draft->fill(['overrides' => $overrides, 'created_by' => $admin->id])->save();

            return $draft;
        });
    }

    /** Paths whose values differ between two sets of overrides. */
    public function changedPaths(array $a, array $b): array
    {
        $va = BalanceSettings::values($a);
        $vb = BalanceSettings::values($b);

        return array_values(array_filter(array_keys($va), fn ($p) => $va[$p] != $vb[$p]));
    }

    /**
     * What reseeding content under the live settings would change on items
     * and hunt creatures, without changing anything.
     */
    public function contentPreview(): array
    {
        $before = $this->snapshot();
        DB::beginTransaction();
        try {
            (new ContentSeeder)->run();
            $after = $this->snapshot();
        } finally {
            DB::rollBack();
        }

        return $this->diff($before, $after);
    }

    /** Reseeds items and creatures under the live settings. */
    public function recalculate(User $admin): array
    {
        $before = $this->snapshot();
        DB::transaction(fn () => (new ContentSeeder)->run());
        $diff = $this->diff($before, $this->snapshot());
        AdminAction::create(['admin_id' => $admin->id, 'target_id' => null, 'action' => 'balance_recalculate', 'details' => ['items' => $diff['items_changed'], 'enemies' => $diff['enemies_changed']]]);

        return $diff;
    }

    private function snapshot(): array
    {
        return [
            'items' => Item::where('rarity', '>=', 1)->get(['id', 'name', 'rarity', 'level_req', 'slot', 'atk', 'def', 'hp'])->keyBy('id')->map->only(['name', 'rarity', 'level_req', 'slot', 'atk', 'def', 'hp'])->all(),
            'enemies' => Enemy::get(['id', 'name', 'rarity', 'level', 'is_boss', 'atk', 'def', 'hp'])->keyBy('id')->map->only(['name', 'rarity', 'level', 'is_boss', 'atk', 'def', 'hp'])->all(),
        ];
    }

    private function diff(array $before, array $after): array
    {
        $out = [];
        foreach (['items', 'enemies'] as $kind) {
            $rows = [];
            foreach ($after[$kind] as $id => $new) {
                $old = $before[$kind][$id] ?? null;
                if ($old && ($old['atk'] != $new['atk'] || $old['def'] != $new['def'] || $old['hp'] != $new['hp'] || $old['rarity'] != $new['rarity'])) {
                    $rows[] = ['id' => $id, 'name' => $new['name'], 'level' => $new['level_req'] ?? $new['level'], 'before' => array_intersect_key($old, array_flip(['rarity', 'atk', 'def', 'hp'])), 'after' => array_intersect_key($new, array_flip(['rarity', 'atk', 'def', 'hp']))];
                }
            }
            $out[$kind.'_changed'] = count($rows);
            $out[$kind] = array_slice($rows, 0, 200);
        }

        return $out;
    }
}
