<?php
require "../include/bittorrent.php";
$legacyHook = $GLOBALS['hook'];
$legacyPlugin = $GLOBALS['plugin'];
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$GLOBALS['hook'] = $hook = $legacyHook;
$GLOBALS['plugin'] = $plugin = $legacyPlugin;
dbconn();
require_once(get_langfile_path());

if ($enabledonation != 'yes') {
    stderr($lang_donate['std_sorry'], $lang_donate['std_do_not_accept_donation']);
}

$wallets = [
    'BTC' => ['name' => 'Bitcoin (BTC)', 'coin' => 'bitcoin', 'uri' => 'bitcoin:'],
    'LTC' => ['name' => 'Litecoin (LTC)', 'coin' => 'litecoin', 'uri' => 'litecoin:'],
    'XMR' => ['name' => 'Monero (XMR)', 'coin' => 'monero', 'uri' => 'monero:'],
    'USDT-TRC20' => ['name' => 'Tether (USDT-TRC20)', 'coin' => 'usdt_trc20', 'uri' => ''],
    'USDC-ERC20' => ['name' => 'USD Coin (USDC-ERC20)', 'coin' => 'usdc_erc20', 'uri' => ''],
];

foreach ($wallets as $code => &$wallet) {
    $wallet['address'] = \App\Models\Setting::getByName('misc.donation_' . $wallet['coin'] . '_address');
    if (!is_string($wallet['address']) || trim($wallet['address']) === '') {
        unset($wallets[$code]);
        continue;
    }
    $wallet['address'] = trim($wallet['address']);
    $wallet['setting'] = 'misc.donation_' . $wallet['coin'] . '_qr';
}
unset($wallet);

$custom = trim((string) \App\Models\Setting::getByName('misc.donation_custom'));
$qrImages = [];
foreach ($wallets as $coin => $wallet) {
    $qrImageUrl = get_donation_qr_image_url($wallet['setting']);
    if ($qrImageUrl !== null) {
        $qrImages[$coin] = $qrImageUrl;
    }
}
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

stdhead($lang_donate['head_donation']);
begin_main_frame();
print("<h2>" . $lang_donate['text_donate'] . "</h2>");
print("<div class=\"text\">" . $lang_donate['text_donation_note'] . "</div>");
if ($custom !== '') {
    print('<div class="text">' . format_comment($custom) . '</div>');
}

print('<div style="display:flex;flex-direction:column;gap:24px;margin:20px 0">');
if ($wallets === []) {
    print('<p class="text">No donation wallets are currently configured.</p>');
} else {
    foreach ($wallets as $coin => $wallet) {
        print('<section class="text" style="flex:1;min-width:280px;padding:16px;border:1px solid #888">');
        print('<h3>' . $escape($wallet['name']) . '</h3>');
        if (isset($qrImages[$coin])) {
            print('<p><img src="' . $escape($qrImages[$coin]) . '" alt="' . $escape($wallet['name']) . ' QR code" style="max-width:220px;width:100%;height:auto"></p>');
        }
        $address = $escape($wallet['address']);
        $addressLink = $wallet['uri'] !== ''
            ? '<a href="' . $escape($wallet['uri'] . $wallet['address']) . '" style="overflow-wrap:anywhere">' . $address . '</a>'
            : '<span style="overflow-wrap:anywhere">' . $address . '</span>';
        print('<p>' . $addressLink . '</p>');
        print('</section>');
    }
}
print('</div>');

end_main_frame();
stdfoot();
