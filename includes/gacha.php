<?php
/**
 * Crates, keys, pity, salvage and the forge.
 *
 * A crate needs a Cache Key to open. Keys are bought with gold (or earned
 * from raids); crates drop from hunting. Odds per tier are in balance.php and
 * are shown to the player before they open anything.
 */

function crate_tier_of(array $item): ?int
{
    foreach (CRATE_TIERS as $tier => $def) {
        if ($def['key'] === ($item['key'] ?? null)) return $tier;
    }
    return null;
}

/** Items a crate of this tier can contain, optionally filtered by rarity. */
function crate_pool(int $tier, ?int $rarity = null): array
{
    $sql = "SELECT * FROM items WHERE source IN ('crate','both') AND slot IN (4,6) AND crate_tier IS NOT NULL AND crate_tier <= ?";
    $params = [$tier];
    if ($rarity !== null) {
        $sql .= ' AND rarity = ?';
        $params[] = $rarity;
    }
    $sql .= ' ORDER BY rarity DESC, slot, name';
    return array_map('item_hydrate', db_all($sql, $params));
}

/** Rolls a rarity for a crate tier, honouring the pity counter. */
function roll_crate_rarity(int $tier, int $pity): int
{
    if ($pity + 1 >= PITY_THRESHOLD) {
        return mt_rand(1, 100) <= 15 ? 6 : 5;
    }
    $odds = CRATE_TIERS[$tier]['odds'];
    $roll = mt_rand(1, 10000) / 100;
    $acc = 0;
    foreach ([6, 5, 4, 3, 2] as $r) {
        $acc += $odds[$r];
        if ($roll <= $acc) return $r;
    }
    return 2;
}

/**
 * Opens a crate. Returns ['item' => ..., 'reel' => [...], 'index' => n, 'pity' => n]
 * or ['error' => '...'].
 */
function open_crate(int $pid, int $crateId): array
{
    $crate = item_get($crateId);
    $tier = $crate ? crate_tier_of($crate) : null;
    if (!$crate || !$tier) return ['error' => 'That is not a crate.'];
    if (!has_item($pid, $crateId)) return ['error' => 'You do not have that crate.'];
    $keyId = item_id_by_key('key_cache');
    if (!has_item($pid, $keyId)) return ['error' => 'You need a Cache Key to open a crate. Keys are sold in the Shop for gold.'];

    $p = player_get($pid, false);
    $rarity = roll_crate_rarity($tier, $p['crate_pity']);
    $pool = [];
    for ($r = $rarity; $r >= 2 && !$pool; $r--) {
        $pool = crate_pool($tier, $r);
    }
    if (!$pool) return ['error' => 'The crate is empty. Tell the game master.'];
    $won = $pool[array_rand($pool)];

    $newPity = $won['rarity'] >= 5 ? 0 : $p['crate_pity'] + 1;
    db_transaction(function () use ($pid, $crateId, $keyId, $won, $newPity) {
        if (!remove_item($pid, $crateId, 1) || !remove_item($pid, $keyId, 1)) {
            throw new RuntimeException('Crate or key missing.');
        }
        give_item($pid, $won['id'], 1, false);
        db_exec('UPDATE players SET crate_pity = ? WHERE pid = ?', [$newPity, $pid]);
        db_exec('INSERT INTO crate_openings (pid, crate_id, item_id, rarity) VALUES (?, ?, ?, ?)', [$pid, $crateId, $won['id'], $won['rarity']]);
    });
    player_forget();

    // Build a reel for the animation: random filler weighted toward low rarity, winner at a fixed index.
    $all = crate_pool($tier);
    $reel = [];
    for ($i = 0; $i < 60; $i++) {
        $r = roll_crate_rarity($tier, 0);
        $cands = array_values(array_filter($all, fn($it) => $it['rarity'] === $r)) ?: $all;
        $reel[] = reel_entry($cands[array_rand($cands)]);
    }
    $index = 52;
    $reel[$index] = reel_entry($won);

    return [
        'item' => item_public($won),
        'reel' => $reel,
        'index' => $index,
        'pity' => $newPity,
        'pity_max' => PITY_THRESHOLD,
    ];
}

function reel_entry(array $item): array
{
    return ['id' => $item['id'], 'name' => $item['name'], 'rarity' => $item['rarity'], 'slot' => $item['slot'], 'glyph' => item_glyph($item)];
}

/** Item fields safe to send to the browser. */
function item_public(array $item): array
{
    return [
        'id' => $item['id'],
        'name' => $item['name'],
        'rarity' => $item['rarity'],
        'rarity_name' => RARITY_NAMES[$item['rarity']] ?? '',
        'slot' => $item['slot'],
        'slot_name' => SLOT_NAMES[$item['slot']] ?? '',
        'levelreq' => $item['levelreq'],
        'atkup' => $item['atkup'],
        'defup' => $item['defup'],
        'hpup' => $item['hpup'],
        'effects' => effect_lines($item['effects']),
        'description' => $item['description'] ?? '',
        'glyph' => item_glyph($item),
    ];
}

/** Recent high-rarity pulls across the whole server for the showcase. */
function recent_big_pulls(int $limit = 12): array
{
    return db_all('SELECT co.*, p.name AS player, i.name AS item_name, i.rarity, i.slot FROM crate_openings co JOIN players p ON p.pid = co.pid JOIN items i ON i.id = co.item_id WHERE co.rarity >= 5 ORDER BY co.id DESC LIMIT ?', [$limit]);
}

// ---------------------------------------------------------------------------
// Salvage and forge
// ---------------------------------------------------------------------------
function salvage_item(int $pid, int $iid, int $qty): ?string
{
    $item = item_get($iid);
    if (!$item || !in_array($item['slot'], [1, 2, 3, 4, 6], true)) return 'Only gear, pets and trinkets can be salvaged.';
    $qty = max(1, $qty);
    if (!has_item($pid, $iid, $qty)) return 'You do not have that many.';
    $dust = (SALVAGE_DUST[$item['rarity']] ?? 1) * $qty;
    db_transaction(function () use ($pid, $iid, $qty, $dust) {
        remove_item($pid, $iid, $qty);
        change_dust($pid, $dust);
    });
    log_line('Salvaged ' . item_tag($item) . ($qty > 1 ? ' ×' . $qty : '') . ' into <b>' . $dust . '</b> dust.', 'info');
    return null;
}

function forge_pool(): array
{
    return array_map('item_hydrate', db_all("SELECT * FROM items WHERE source IN ('crate','both') AND slot IN (4,6) AND rarity >= 5 AND crate_tier IS NOT NULL ORDER BY rarity DESC, slot, name"));
}

function forge_item(int $pid, int $iid): ?string
{
    $item = item_get($iid);
    if (!$item || $item['rarity'] < 5 || !in_array($item['source'], ['crate', 'both'], true) || $item['crate_tier'] === null) return 'That cannot be forged.';
    $cost = FORGE_COST[$item['rarity']];
    $p = player_get($pid, false);
    if ($p['dust'] < $cost) return 'You need ' . number_format($cost) . ' dust (you have ' . number_format($p['dust']) . ').';
    $n = db_exec('UPDATE players SET dust = dust - ? WHERE pid = ? AND dust >= ?', [$cost, $pid, $cost]);
    if (!$n) return 'Not enough dust.';
    give_item($pid, $iid, 1, false);
    player_forget();
    log_line('The forge glows and yields ' . item_tag($item) . '.', 'crate');
    return null;
}

// ---------------------------------------------------------------------------
// Gold shop
// ---------------------------------------------------------------------------
function buy_with_gold(int $pid, string $key, int $qty): ?string
{
    $prices = GOLD_PRICES[$key] ?? null;
    if (!$prices || !isset($prices[$qty])) return 'That bundle does not exist.';
    $cost = $prices[$qty];
    $iid = item_id_by_key($key);
    if (!$iid) return 'Item missing.';
    $n = db_exec('UPDATE players SET gold = gold - ? WHERE pid = ? AND gold >= ?', [$cost, $pid, $cost]);
    if (!$n) return 'You need ' . number_format($cost) . ' gold for that.';
    give_item($pid, $iid, $qty, false);
    player_forget();
    log_line('Bought ' . item_tag($iid) . ' ×' . $qty . ' for ' . icon('gold') . ' ' . number_format($cost) . '.', 'reward');
    return null;
}

/** Silver merchant stock: potions. */
function merchant_stock(): array
{
    return [
        ['key' => 'potion_hp', 'price' => 120],
        ['key' => 'potion_energy', 'price' => 200],
        ['key' => 'potion_hp_greater', 'price' => 900],
        ['key' => 'potion_energy_greater', 'price' => 1400],
    ];
}

function buy_with_silver(int $pid, string $key, int $qty): ?string
{
    $qty = max(1, min(50, $qty));
    $entry = null;
    foreach (merchant_stock() as $s) {
        if ($s['key'] === $key) $entry = $s;
    }
    if (!$entry) return 'The merchant does not sell that.';
    $cost = $entry['price'] * $qty;
    $iid = item_id_by_key($key);
    $n = db_exec('UPDATE players SET silver = silver - ? WHERE pid = ? AND silver >= ?', [$cost, $pid, $cost]);
    if (!$n) return 'You need ' . number_format($cost) . ' silver for that.';
    give_item($pid, $iid, $qty, false);
    player_forget();
    log_line('Bought ' . item_tag($iid) . ' ×' . $qty . ' for ' . icon('silver') . ' ' . number_format($cost) . '.', 'reward');
    return null;
}

// ---------------------------------------------------------------------------
// Real-money gold (Stripe Checkout without an SDK)
// ---------------------------------------------------------------------------
function stripe_enabled(): bool
{
    return (bool)config('stripe.secret_key') && (bool)config('stripe.webhook_secret');
}

function stripe_request(string $path, array $params): array
{
    $ch = curl_init('https://api.stripe.com/v1/' . $path);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($params),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD => config('stripe.secret_key') . ':',
        CURLOPT_TIMEOUT => 20,
    ]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $data = json_decode((string)$body, true) ?: [];
    if ($status >= 400) {
        throw new RuntimeException($data['error']['message'] ?? 'Payment provider error.');
    }
    return $data;
}

/** Creates a pending order and a Stripe Checkout session. Returns the redirect URL. */
function gold_checkout(int $pid, string $package): string
{
    $pkg = GOLD_PACKAGES[$package] ?? null;
    if (!$pkg) throw new InvalidArgumentException('Unknown package.');
    db_exec('INSERT INTO gold_orders (pid, package, gold, amount, currency, provider, status) VALUES (?, ?, ?, ?, ?, ?, ?)', [$pid, $package, $pkg['gold'], $pkg['price'], config('stripe.currency', 'gbp'), 'stripe', 'pending']);
    $orderId = db_insert_id();
    $base = rtrim((string)config('app_url'), '/');
    $session = stripe_request('checkout/sessions', [
        'mode' => 'payment',
        'success_url' => $base . '/shop.php?paid=1',
        'cancel_url' => $base . '/shop.php?cancelled=1',
        'client_reference_id' => (string)$orderId,
        'metadata[order_id]' => (string)$orderId,
        'line_items[0][quantity]' => 1,
        'line_items[0][price_data][currency]' => config('stripe.currency', 'gbp'),
        'line_items[0][price_data][unit_amount]' => $pkg['price'],
        'line_items[0][price_data][product_data][name]' => $pkg['label'] . ' (' . number_format($pkg['gold']) . ' gold)',
    ]);
    db_exec('UPDATE gold_orders SET provider_ref = ? WHERE id = ?', [$session['id'], $orderId]);
    return $session['url'];
}

/** Verifies a Stripe-Signature header against the raw payload. */
function stripe_verify_signature(string $payload, string $header, string $secret, int $tolerance = 300): bool
{
    $ts = null;
    $sigs = [];
    foreach (explode(',', $header) as $part) {
        [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
        if ($k === 't') $ts = (int)$v;
        if ($k === 'v1') $sigs[] = $v;
    }
    if (!$ts || !$sigs || abs(time() - $ts) > $tolerance) return false;
    $expected = hash_hmac('sha256', $ts . '.' . $payload, $secret);
    foreach ($sigs as $s) {
        if (hash_equals($expected, $s)) return true;
    }
    return false;
}

/** Credits an order exactly once. */
function gold_order_fulfil(int $orderId, string $providerRef): bool
{
    $n = db_exec("UPDATE gold_orders SET status = 'paid', paid_at = NOW(), provider_ref = ? WHERE id = ? AND status = 'pending'", [$providerRef, $orderId]);
    if ($n === 0) return false;
    $o = db_row('SELECT * FROM gold_orders WHERE id = ?', [$orderId]);
    change_gold((int)$o['pid'], (int)$o['gold'], false);
    return true;
}
