<?php

namespace App\Game;

use App\Models\BalanceVersion;
use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Balance overrides edited in the admin panel, layered over config/game.php.
 * The newest published version is live: it is applied to config('game') when
 * the app boots, and re-applied by long-running workers when it changes.
 */
final class BalanceSettings
{
    private const CACHE = 'balance.live';

    /** config('game') as the file defines it, before any overrides. */
    private static ?array $defaults = null;

    public static function defaults(): array
    {
        return self::$defaults ??= config('game');
    }

    /** The default value at $path, keeping only numbers for maps. */
    public static function default(string $path): mixed
    {
        $v = Arr::get(self::defaults(), $path);

        return is_array($v) && BalanceSchema::fields()[$path]['type'] === 'map' ? array_filter($v, 'is_numeric') : $v;
    }

    /** @return array{id:?int, overrides:array} the live version */
    public static function live(): array
    {
        return Cache::rememberForever(self::CACHE, function () {
            $v = BalanceVersion::where('status', BalanceVersion::PUBLISHED)->latest('id')->first();

            return ['id' => $v?->id, 'overrides' => $v?->overrides ?? []];
        });
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE);
    }

    /**
     * Applies the live version to $app's config('game') (default: the current
     * app), if not already. Quietly does nothing before the table exists.
     */
    public static function boot(?Container $app = null): void
    {
        $app ??= app();
        try {
            $live = self::live();
        } catch (Throwable) {
            return;
        }
        if ($app->bound('balance.applied') && $app->make('balance.applied') === $live['id']) {
            return;
        }
        $config = $app->make('config');
        $config->set('game', self::defaults());
        self::apply($live['overrides'], $config);
        $app->instance('balance.applied', $live['id']);
    }

    /** Writes $overrides into config('game'). Unknown paths are ignored. */
    public static function apply(array $overrides, ?Repository $config = null): void
    {
        $config ??= config();
        $fields = BalanceSchema::fields();
        foreach ($overrides as $path => $value) {
            if (! isset($fields[$path])) {
                continue;
            }
            if ($fields[$path]['type'] === 'map') {
                foreach ((array) $value as $k => $v) {
                    $config->set("game.$path.$k", $v);
                }
            } else {
                $config->set("game.$path", $value);
            }
        }
    }

    /** The full set of values the $overrides give, by schema path (defaults where not overridden). */
    public static function values(array $overrides): array
    {
        $out = [];
        foreach (array_keys(BalanceSchema::fields()) as $path) {
            $d = self::default($path);
            $out[$path] = isset($overrides[$path]) && is_array($d) ? array_replace($d, $overrides[$path]) : ($overrides[$path] ?? $d);
        }

        return $out;
    }

    /**
     * Runs $fn with config('game') set to the defaults plus $overrides, then
     * puts the current config back.
     */
    public static function with(array $overrides, Closure $fn): mixed
    {
        $before = config('game');
        config(['game' => self::defaults()]);
        self::apply($overrides);
        try {
            return $fn();
        } finally {
            config(['game' => $before]);
        }
    }

    /**
     * Checks submitted values against the schema and returns only those that
     * differ from the defaults (so a default change in config/game.php still
     * flows through for untouched settings).
     *
     * @throws ValidationException
     */
    public static function clean(array $values): array
    {
        $fields = BalanceSchema::fields();
        $errors = [];
        $out = [];
        foreach ($values as $path => $value) {
            $f = $fields[$path] ?? null;
            if (! $f) {
                $errors[$path] = 'Unknown setting.';

                continue;
            }
            $d = self::default($path);
            $bad = fn ($v) => ! is_numeric($v) || $v < $f['min'] || $v > $f['max'];
            if ($f['type'] === 'number') {
                if ($bad($value)) {
                    $errors[$path] = "{$f['label']}: enter a number from {$f['min']} to {$f['max']}.";

                    continue;
                }
                $value += 0;
                if ($value != $d) {
                    $out[$path] = $value;
                }

                continue;
            }
            if (! is_array($value) || count($value) !== count($d) || array_diff_key($d, $value) || ($f['type'] === 'list' && ! array_is_list($value))) {
                $errors[$path] = "{$f['label']}: the entries don't match.";

                continue;
            }
            foreach ($value as $v) {
                if ($bad($v)) {
                    $errors[$path] = "{$f['label']}: every entry must be a number from {$f['min']} to {$f['max']}.";

                    continue 2;
                }
            }
            $value = array_map(fn ($v) => $v + 0, $value);
            if (! empty($f['positive_total']) && array_sum($value) <= 0) {
                $errors[$path] = "{$f['label']}: at least one entry must be above 0.";

                continue;
            }
            if (! empty($f['ascending'])) {
                $sorted = $value;
                sort($sorted);
                if ($sorted !== array_values($value)) {
                    $errors[$path] = "{$f['label']}: each entry must be at least the one before it.";

                    continue;
                }
            }
            if ($f['type'] === 'list') {
                if ($value != $d) {
                    $out[$path] = $value;
                }

                continue;
            }
            $changed = array_filter($value, fn ($v, $k) => $v != $d[$k], ARRAY_FILTER_USE_BOTH);
            if ($changed) {
                $out[$path] = $changed;
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }
}
