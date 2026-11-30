<?php
/**
 * HTML rendering helpers. Everything here returns strings; pages echo them.
 */

function page_start(string $title, array $opts = []): void
{
    $GLOBALS['page_title'] = $title;
    $GLOBALS['page_opts'] = $opts;
    require APP_ROOT . '/includes/layout/header.php';
}

function page_end(): void
{
    require APP_ROOT . '/includes/layout/footer.php';
}

function icon(string $name, string $class = ''): string
{
    return '<svg class="ico ico-' . e($name) . ' ' . e($class) . '" aria-hidden="true"><use href="#i-' . e($name) . '"></use></svg>';
}

function rarity_class(int $rarity): string
{
    return 'r' . max(0, min(6, $rarity));
}

function rarity_name(int $rarity): string
{
    return RARITY_NAMES[$rarity] ?? 'Unknown';
}

/** Glyph key used for an item's picture. */
function item_glyph(array $item): string
{
    return match ((int)$item['slot']) {
        SLOT_WEAPON => 'sword',
        SLOT_SHIELD => 'shield',
        SLOT_ARMOUR => 'armour',
        SLOT_PET => 'pet',
        SLOT_USE => 'potion',
        SLOT_TRINKET => 'trinket',
        SLOT_CRATE => 'crate',
        SLOT_KEY => 'key',
        default => 'trinket',
    };
}

/** Human readable effect lines for an item. */
function effect_lines(array $effects): array
{
    $out = [];
    foreach ($effects as $k => $v) {
        if (isset(EFFECT_KEYS[$k]) && $v) {
            $out[] = sprintf(EFFECT_KEYS[$k], $v);
        }
    }
    return $out;
}

/** Tooltip body for an item. */
function item_tooltip(array $item, ?array $player = null): string
{
    $h = '<div class="tip-head ' . rarity_class($item['rarity']) . '">' . e($item['name']) . '</div>';
    $h .= '<div class="tip-sub">' . ($item['rarity'] ? e(rarity_name($item['rarity'])) . ' · ' : '') . e(SLOT_NAMES[$item['slot']] ?? 'Item') . '</div>';
    $stats = [];
    if ($item['atkup']) $stats[] = icon('atk') . ' +' . $item['atkup'] . ' Atk';
    if ($item['defup']) $stats[] = icon('def') . ' +' . $item['defup'] . ' Def';
    if ($item['hpup']) $stats[] = icon('hp') . ' +' . $item['hpup'] . ' HP';
    if ($stats) $h .= '<div class="tip-stats">' . implode('<br>', $stats) . '</div>';
    $fx = effect_lines($item['effects']);
    if ($item['useaction'] === USE_CONSUME && $item['effects']) {
        $fx = [];
        foreach ($item['effects'] as $k => $v) {
            $fx[] = match ($k) {
                'hp_pct' => 'Restores ' . $v . '% of max HP',
                'hp' => 'Restores ' . $v . ' HP',
                'energy' => 'Restores ' . $v . ' energy',
                'gold' => 'Contains ' . $v . ' gold',
                default => '',
            };
        }
        $fx = array_filter($fx);
    }
    if ($fx) $h .= '<div class="tip-fx">' . implode('<br>', array_map('e', $fx)) . '</div>';
    if (!empty($item['description'])) $h .= '<div class="tip-desc">' . e($item['description']) . '</div>';
    if ($item['useaction'] === USE_WEAR) {
        [$stat, $label] = item_requirement($item);
        $ok = $player ? can_use($item, $player) : true;
        $h .= '<div class="tip-req ' . ($ok ? 'ok' : 'bad') . '">Requires ' . $item['levelreq'] . ' ' . e($label) . '</div>';
    }
    return $h;
}

/** Inline item name with a hover/tap tooltip. */
function item_tag($item, ?array $player = null): string
{
    if (!is_array($item)) {
        $item = item_get((int)$item);
    }
    if (!$item) return '<span class="item r0">Unknown item</span>';
    $player = $player ?? (is_logged_in() ? player_get(current_pid()) : null);
    return '<span class="item ' . rarity_class($item['rarity']) . '" tabindex="0"><span class="item-name">' . e($item['name']) . '</span><span class="tip">' . item_tooltip($item, $player) . '</span></span>';
}

function enemy_tooltip(array $e): string
{
    $h = '<div class="tip-head ' . rarity_class($e['rarity']) . '">' . e($e['name']) . '</div>';
    $h .= '<div class="tip-sub">' . e(rarity_name($e['rarity'])) . ' · Level ' . (int)$e['level'] . (!empty($e['zone']) ? ' · ' . e($e['zone']) : '') . '</div>';
    $h .= '<div class="tip-stats">' . icon('hp') . ' ' . number_format($e['hp']) . ' HP<br>' . icon('atk') . ' ' . $e['atk'] . ' Atk<br>' . icon('def') . ' ' . $e['def'] . ' Def</div>';
    return $h;
}

function enemy_tag($e): string
{
    if (!is_array($e)) $e = enemy_get((int)$e);
    if (!$e) return '<span class="item r0">something</span>';
    return '<span class="item ' . rarity_class($e['rarity']) . '" tabindex="0"><span class="item-name">' . e($e['name']) . '</span><span class="tip">' . enemy_tooltip($e) . '</span></span>';
}

/** A big enemy card for the hunt and bestiary pages. */
function enemy_card(array $e, string $extra = ''): string
{
    $h = '<div class="enemy-card ' . rarity_class($e['rarity']) . '">';
    $h .= sigil($e['name'], $e['rarity'], 'lg');
    $h .= '<div class="enemy-body"><div class="enemy-name">' . e($e['name']) . '</div>';
    $h .= '<div class="enemy-meta"><span class="badge ' . rarity_class($e['rarity']) . '">' . e(rarity_name($e['rarity'])) . '</span> Level ' . (int)$e['level'] . (!empty($e['zone']) ? ' · ' . e($e['zone']) : '') . '</div>';
    $h .= '<div class="enemy-stats">' . icon('hp') . ' ' . number_format($e['hp']) . ' <span class="sep">·</span> ' . icon('atk') . ' ' . $e['atk'] . ' <span class="sep">·</span> ' . icon('def') . ' ' . $e['def'] . '</div>';
    $h .= $extra . '</div></div>';
    return $h;
}

/** Deterministic gradient avatar with an initial. */
function sigil(string $name, int $rarity = 1, string $size = ''): string
{
    $hash = crc32(strtolower($name));
    $h1 = $hash % 360;
    $h2 = ($hash >> 8) % 360;
    $initial = mb_strtoupper(mb_substr(trim($name), 0, 1));
    return '<span class="sigil ' . rarity_class($rarity) . ' ' . e($size) . '" style="--h1:' . $h1 . ';--h2:' . $h2 . '">' . e($initial) . '</span>';
}

/** Item picture: glyph on a rarity-coloured plate. */
function item_art(array $item, string $size = ''): string
{
    return '<span class="art ' . rarity_class($item['rarity']) . ' ' . e($size) . '">' . icon($item_glyph = item_glyph($item), 'glyph') . '</span>';
}

/** Card used in the inventory grid and crate pools. */
function item_card(array $item, ?array $player = null, string $actions = '', ?int $amount = null): string
{
    $h = '<div class="card item-card ' . rarity_class($item['rarity']) . '">';
    $h .= '<div class="item-card-top">' . item_art($item) . '<div class="item-card-title">' . item_tag($item, $player);
    if ($amount !== null && $amount > 1) $h .= ' <span class="qty">×' . $amount . '</span>';
    $h .= '<div class="muted small">' . ($item['rarity'] ? e(rarity_name($item['rarity'])) . ' ' : '') . e(SLOT_NAMES[$item['slot']] ?? '') . ($item['useaction'] === USE_WEAR ? ' · req ' . $item['levelreq'] : '') . '</div></div></div>';
    $stats = [];
    if ($item['atkup']) $stats[] = icon('atk') . '+' . $item['atkup'];
    if ($item['defup']) $stats[] = icon('def') . '+' . $item['defup'];
    if ($item['hpup']) $stats[] = icon('hp') . '+' . $item['hpup'];
    $fx = $item['useaction'] === USE_WEAR ? effect_lines($item['effects']) : [];
    if ($stats || $fx) {
        $h .= '<div class="item-card-stats">' . implode(' ', $stats);
        if ($fx) $h .= '<div class="fx">' . implode('<br>', array_map('e', $fx)) . '</div>';
        $h .= '</div>';
    }
    if ($actions) $h .= '<div class="item-card-actions">' . $actions . '</div>';
    return $h . '</div>';
}

function stat_bar(int $cur, int $max, string $kind, string $label = ''): string
{
    $pct = $max > 0 ? max(0, min(100, (int)round($cur / $max * 100))) : 0;
    return '<div class="bar bar-' . e($kind) . '" title="' . e($label) . '"><span class="bar-fill" style="width:' . $pct . '%"></span><span class="bar-text">' . icon($kind) . ' ' . number_format($cur) . ' / ' . number_format($max) . '</span></div>';
}

function render_log(array $lines, string $class = ''): string
{
    if (!$lines) return '';
    $h = '<div class="log ' . e($class) . '">';
    foreach ($lines as $l) {
        $h .= '<div class="log-line log-' . e($l['kind']) . '">' . $l['html'] . '</div>';
    }
    return $h . '</div>';
}

function flash_html(): string
{
    $h = '';
    foreach (take_flashes() as $f) {
        $h .= '<div class="flash flash-' . e($f['type']) . '">' . e($f['message']) . '</div>';
    }
    return $h;
}

function btn(string $label, string $name, string $value, string $class = 'btn'): string
{
    return '<button class="' . e($class) . '" name="' . e($name) . '" value="' . e($value) . '">' . $label . '</button>';
}

/** A one-button POST form with CSRF. */
function action_form(string $action, array $fields, string $label, string $class = 'btn', string $confirm = ''): string
{
    $h = '<form method="post" action="' . e($action) . '" class="inline"' . ($confirm ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . csrf_field();
    foreach ($fields as $k => $v) {
        $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    }
    return $h . '<button class="' . e($class) . '">' . $label . '</button></form>';
}

function nav_items(): array
{
    return [
        ['index.php', 'Home', 'home'],
        ['hunt.php', 'Hunt', 'sword'],
        ['player.php', 'Player', 'user'],
        ['inventory.php', 'Inventory', 'bag'],
        ['crates.php', 'Crates', 'crate'],
        ['shop.php', 'Shop', 'gold'],
        ['auctionHouse.php', 'Auctions', 'gavel'],
        ['training.php', 'Training', 'atk'],
        ['rankings.php', 'Blood Ranks', 'skull'],
        ['raid.php', 'Raids', 'boss'],
        ['enemies.php', 'Bestiary', 'book'],
    ];
}

/** Cache-busting token for a static file: changes whenever the file does. */
function asset_version(string $path): string
{
    $t = @filemtime(dirname(__DIR__) . '/' . $path);
    return $t ? (string)$t : APP_VERSION;
}

/** Browse / Sell / My listings tabs shared by the auction pages. */
function auction_tabs(string $active): string
{
    $mine = (int)db_val('SELECT COUNT(*) FROM auctions WHERE pid = ? AND status < 2', [current_pid()]);
    $tabs = [
        'browse' => ['listAuctions.php', icon('gavel') . ' Browse'],
        'sell' => ['newAuction.php', icon('bag') . ' Sell an item'],
        'mine' => ['manageAuctions.php', icon('user') . ' My listings' . ($mine ? ' <span class="tab-count">' . $mine . '</span>' : '')],
    ];
    $h = '<div class="tabs">';
    foreach ($tabs as $key => [$href, $label]) {
        $h .= '<a href="' . $href . '" class="' . ($key === $active ? 'active' : '') . '">' . $label . '</a>';
    }
    return $h . '</div>';
}

