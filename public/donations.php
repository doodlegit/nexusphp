<?php
require_once("../include/bittorrent.php");
$legacyHook = $GLOBALS['hook'];
$legacyPlugin = $GLOBALS['plugin'];
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$GLOBALS['hook'] = $hook = $legacyHook;
$GLOBALS['plugin'] = $plugin = $legacyPlugin;
dbconn();
require_once(get_langfile_path('donate.php'));

$wallets = [
    'BTC' => ['name' => 'Bitcoin (BTC)', 'coin' => 'bitcoin', 'uri' => 'bitcoin:'],
    'LTC' => ['name' => 'Litecoin (LTC)', 'coin' => 'litecoin', 'uri' => 'litecoin:'],
    'XMR' => ['name' => 'Monero (XMR)', 'coin' => 'monero', 'uri' => 'monero:'],
    'USDT-TRC20' => ['name' => 'Tether (USDT-TRC20)', 'coin' => 'usdt_trc20', 'uri' => ''],
    'USDC-ERC20' => ['name' => 'USD Coin (USDC-ERC20)', 'coin' => 'usdc_erc20', 'uri' => ''],
];
foreach ($wallets as $code => &$wallet) {
    $wallet['address'] = \App\Models\Setting::getByName('misc.vip_' . $wallet['coin'] . '_address');
    $wallet['address'] = is_string($wallet['address']) ? trim($wallet['address']) : '';
    $wallet['setting'] = 'misc.vip_' . $wallet['coin'] . '_qr';
    $wallet['qr_url'] = get_donation_qr_image_url($wallet['setting']);
    if ($wallet['address'] === '' && $wallet['qr_url'] === null) {
        unset($wallets[$code]);
    }
}
unset($wallet);

$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$paymentGateway = app(\App\Payments\PaymentGatewayService::class);
$checkoutMethods = [
    'paypal' => $paymentGateway->isAvailable('paypal'),
    'card' => $paymentGateway->isAvailable('stripe'),
];
$configuredBaseUrl = trim((string) get_setting('basic.BASEURL'));
if ($configuredBaseUrl === '') {
    $configuredBaseUrl = (string) config('app.url');
}
$siteBaseUrl = preg_match('~\Ahttps?://~i', $configuredBaseUrl)
    ? rtrim($configuredBaseUrl, '/')
    : get_protocol_prefix() . trim($configuredBaseUrl, '/');
$orderResult = null;
$paymentResult = null;
$loadVipOrder = static function (int $requestId): ?array {
    $request = \Illuminate\Support\Facades\DB::table('account_requests')
        ->join('users', 'users.id', '=', 'account_requests.user_id')
        ->where('account_requests.id', $requestId)
        ->where('account_requests.type', 'donation')
        ->first([
            'account_requests.id',
            'account_requests.plan',
            'account_requests.user_id',
            'users.username',
            'users.email',
        ]);
    if (!$request) {
        return null;
    }

    $activeCheckout = \Illuminate\Support\Facades\DB::table('payment_transactions')
        ->where('account_request_id', $requestId)
        ->where('status', 'pending')
        ->exists();
    return [
        'username' => $request->username,
        'plan' => $request->plan,
        'user_id' => (int) $request->user_id,
        'request_id' => (int) $request->id,
        'email' => $request->email,
        'allow_checkout' => !$activeCheckout,
    ];
};

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'checkout') {
    $provider = is_string($_POST['provider'] ?? null) ? $_POST['provider'] : '';
    $checkoutToken = is_string($_POST['checkout_token'] ?? null) ? $_POST['checkout_token'] : '';
    $checkoutData = null;
    if ($checkoutToken !== '') {
        try {
            $checkoutData = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($checkoutToken), true);
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            $checkoutData = null;
        }
    }
    if (
        !in_array($provider, ['paypal', 'stripe'], true)
        || !is_array($checkoutData)
        || (int) ($checkoutData['expires_at'] ?? 0) < time()
        || ($provider === 'paypal' ? !$checkoutMethods['paypal'] : !$checkoutMethods['card'])
    ) {
        stderr('Payment unavailable', 'The payment request could not be verified or this payment method is not enabled.');
    }

    \Nexus\Database\RuntimeMigrations::ensureAccountRequestsTable();
    \Nexus\Database\RuntimeMigrations::ensurePaymentTables();
    $accountRequest = \Illuminate\Support\Facades\DB::table('account_requests')
        ->join('users', 'users.id', '=', 'account_requests.user_id')
        ->where('account_requests.id', (int) ($checkoutData['request_id'] ?? 0))
        ->where('account_requests.type', 'donation')
        ->where('account_requests.status', 'pending')
        ->first(['account_requests.id', 'users.email']);
    if (!$accountRequest || !hash_equals((string) $accountRequest->email, (string) ($checkoutData['email'] ?? ''))) {
        stderr('Payment unavailable', 'This VIP order is no longer available for payment.');
    }

    try {
        $checkoutUrl = $paymentGateway->createCheckout((int) $accountRequest->id, $provider, $siteBaseUrl);
    } catch (\RuntimeException $exception) {
        $orderResult = $loadVipOrder((int) $accountRequest->id);
        $paymentResult = ['status' => 'error', 'message' => $exception->getMessage()];
    }
    if (isset($checkoutUrl)) {
        header('Location: ' . $checkoutUrl);
        exit;
    }
} elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'order') {
    failedloginscheck('Donation Signup');
    if ($iv === 'yes') {
        check_code($_POST['imagehash'] ?? null, $_POST['imagestring'] ?? null, 'donations.php');
    }
    $username = trim(is_string($_POST['username'] ?? null) ? $_POST['username'] : '');
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $emailInput = trim(is_string($_POST['email'] ?? null) ? $_POST['email'] : '');
    $plan = is_string($_POST['plan'] ?? null) ? $_POST['plan'] : '';
    if (!in_array($plan, ['30days', 'lifetime'], true)) {
        stderr('Invalid order', 'Choose a valid VIP plan.');
    }
    if (!validusername($username)) {
        stderr('Invalid username', 'Usernames must be 3-20 letters or numbers.');
    }
    if (mb_strlen($password) < 6 || mb_strlen($password) > 40) {
        stderr('Invalid password', 'Password must be between 6 and 40 characters.');
    }
    $email = safe_email(htmlspecialchars($emailInput, ENT_QUOTES, 'UTF-8'));
    if (!check_email($email) || !validemail($email)) {
        stderr('Invalid email', 'Enter a valid email address.');
    }
    if (EmailBanned($email) || !EmailAllowed($email)) {
        stderr('Invalid email', 'This email address cannot be used.');
    }
    if (
        \Illuminate\Support\Facades\DB::table('users')->where('username', $username)->exists()
        || \Illuminate\Support\Facades\DB::table('users')->where('email', $email)->exists()
    ) {
        stderr('Account unavailable', 'That username or email address is already in use.');
    }
    if ((int) \Illuminate\Support\Facades\DB::table('users')->count() >= (int) $maxusers) {
        stderr('Account limit reached', 'The site cannot accept additional accounts right now.');
    }

    \Nexus\Database\RuntimeMigrations::ensureAccountRequestsTable();
    \Nexus\Database\RuntimeMigrations::ensurePaymentTables();
    $secret = mksecret();
    $passwordHash = hash('sha256', $secret . hash('sha256', $password));
    $authKey = hash('sha256', mksecret(32));
    $createdRequest = \Illuminate\Support\Facades\DB::transaction(function () use ($username, $email, $plan, $secret, $passwordHash, $authKey) {
        $now = date('Y-m-d H:i:s');
        $userId = \Illuminate\Support\Facades\DB::table('users')->insertGetId([
            'username' => $username,
            'passhash' => $passwordHash,
            'passkey' => md5($username . $now . $passwordHash),
            'secret' => $secret,
            'auth_key' => $authKey,
            'editsecret' => '',
            'email' => $email,
            'country' => 8,
            'gender' => 'N/A',
            'status' => 'pending',
            'class' => (int) get_setting('authority.defaultclass', \App\Models\User::CLASS_USER),
            'invites' => (int) get_setting('main.invite_count', 0),
            'added' => $now,
            'last_access' => $now,
            'lang' => (int) get_langid_from_langcookie(),
            'stylesheet' => (int) get_setting('main.defstylesheet', 1),
            'uploaded' => max(0, (int) get_setting('main.iniupload')),
        ]);
        $requestId = \Illuminate\Support\Facades\DB::table('account_requests')->insertGetId([
            'user_id' => $userId,
            'type' => 'donation',
            'plan' => $plan,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['user_id' => (int) $userId, 'request_id' => (int) $requestId];
    });
    $userInfo = \App\Models\User::query()->find($createdRequest['user_id'], \App\Models\User::$commonFields);
    fire_event('user_created', $userInfo);
    $orderResult = [
        'username' => $username,
        'plan' => $plan,
        'user_id' => $createdRequest['user_id'],
        'request_id' => $createdRequest['request_id'],
        'email' => $email,
        'allow_checkout' => true,
    ];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['payment_return'])) {
    $provider = is_string($_GET['payment_return']) ? $_GET['payment_return'] : '';
    $paymentId = is_string($_GET['payment'] ?? null) ? $_GET['payment'] : '';
    $providerReference = $provider === 'paypal'
        ? (is_string($_GET['token'] ?? null) ? $_GET['token'] : '')
        : (is_string($_GET['session_id'] ?? null) ? $_GET['session_id'] : '');
    try {
        $paymentStatus = $paymentGateway->completeReturn($provider, $paymentId, $providerReference);
        $paymentResult = ['status' => $paymentStatus];
    } catch (\RuntimeException $exception) {
        $paymentResult = ['status' => 'error', 'message' => $exception->getMessage()];
    }
} elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && ($_GET['payment_cancelled'] ?? '') === '1') {
    $provider = is_string($_GET['provider'] ?? null) ? $_GET['provider'] : '';
    $paymentId = is_string($_GET['payment'] ?? null) ? $_GET['payment'] : '';
    try {
        $cancelStatus = $paymentGateway->cancelReturn($provider, $paymentId);
        $paymentResult = ['status' => $cancelStatus === 'paid' ? 'paid' : 'cancelled'];
    } catch (\RuntimeException $exception) {
        $paymentResult = ['status' => 'error', 'message' => $exception->getMessage()];
    }
    if (\Illuminate\Support\Str::isUuid($paymentId)) {
        $requestId = \Illuminate\Support\Facades\DB::table('payment_transactions')->where('id', $paymentId)->value('account_request_id');
        if ($requestId) {
            $orderResult = $loadVipOrder((int) $requestId);
        }
    }
}

if (isset($_GET['payment_return']) && is_string($_GET['payment'] ?? null) && \Illuminate\Support\Str::isUuid($_GET['payment'])) {
    \Nexus\Database\RuntimeMigrations::ensurePaymentTables();
    $requestId = \Illuminate\Support\Facades\DB::table('payment_transactions')
        ->where('id', $_GET['payment'])
        ->value('account_request_id');
    if ($requestId) {
        $orderResult = $loadVipOrder((int) $requestId);
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'txid') {
    $username = trim(is_string($_POST['username'] ?? null) ? $_POST['username'] : '');
    $email = trim(is_string($_POST['email'] ?? null) ? $_POST['email'] : '');
    $txid = trim(is_string($_POST['txid'] ?? null) ? $_POST['txid'] : '');
    if ($username === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/\A[a-fA-F0-9]{64}\z/', $txid)) {
        stderr('Invalid report', 'Enter your username, valid email address, and 64-character TXID.');
    }

    \Nexus\Database\RuntimeMigrations::ensureAccountRequestsTable();
    $reportAccepted = \Illuminate\Support\Facades\DB::transaction(function () use ($username, $email, $txid) {
        if (\Illuminate\Support\Facades\DB::table('account_requests')->where('txid', strtolower($txid))->exists()) {
            return false;
        }
        $request = \Illuminate\Support\Facades\DB::table('account_requests')
            ->join('users', 'users.id', '=', 'account_requests.user_id')
            ->where('account_requests.type', 'donation')
            ->where('account_requests.status', 'pending')
            ->where('users.username', $username)
            ->where('users.email', $email)
            ->select('account_requests.id')
            ->lockForUpdate()
            ->first();
        if (!$request) {
            return false;
        }
        $updated = \Illuminate\Support\Facades\DB::table('account_requests')
            ->where('id', $request->id)
            ->whereNull('txid')
            ->update(['txid' => strtolower($txid), 'updated_at' => now()]);

        return $updated === 1;
    });
    if (!$reportAccepted) {
        stderr('Report unavailable', 'No pending donation request was found for those details, or a TXID was already submitted.');
    }
    $reportSubmitted = true;
}

stdhead('Donations');
begin_main_frame();
print('<h2>Order VIP account</h2>');

if ($orderResult !== null) {
    print('<p class="text">Account request recorded for <b>' . $escape($orderResult['username']) . '</b>. No email verification is required; staff must approve the account after checking your payment.</p>');
    if ($paymentResult !== null) {
        if ($paymentResult['status'] === 'paid') {
            print('<p class="text">Payment confirmed. Your account request remains pending until staff approves it.</p>');
        } elseif ($paymentResult['status'] === 'pending') {
            print('<p class="text">Payment is still processing. Your account remains pending staff approval.</p>');
        } elseif ($paymentResult['status'] === 'cancelled') {
            print('<p class="text">Checkout was cancelled. Your order remains pending and you may choose a payment method again.</p>');
        } else {
            print('<p class="text">Payment could not be completed: ' . $escape((string) ($paymentResult['message'] ?? 'Unknown payment error.')) . '</p>');
        }
    }
    print('<p class="text">Selected plan: ' . ($orderResult['plan'] === '30days' ? '30 Days (30 USD)' : 'Lifetime (250 USD)') . '</p>');
    if ($wallets === []) {
        print('<p class="text">No VIP payment wallets are currently configured. Please contact the site staff.</p>');
    } else {
        print('<h3>Send payment to one of these addresses</h3>');
        foreach ($wallets as $coin => $wallet) {
            print('<div class="text" style="margin:16px 0">');
            $address = $escape($wallet['address']);
            $addressLink = $wallet['uri'] !== ''
                ? '<a href="' . $escape($wallet['uri'] . $wallet['address']) . '" style="overflow-wrap:anywhere">' . $address . '</a>'
                : '<span style="overflow-wrap:anywhere">' . $address . '</span>';
            if ($wallet['address'] !== '') {
                print('<p><b>' . $escape($wallet['name']) . ':</b> ' . $addressLink . '</p>');
            } else {
                print('<p><b>' . $escape($wallet['name']) . '</b></p>');
            }
            if ($wallet['qr_url'] !== null) {
                print('<p><img src="' . $escape($wallet['qr_url']) . '" alt="' . $escape($wallet['name']) . ' QR code" style="max-width:220px;width:100%;height:auto"></p>');
            }
            print('</div>');
        }
    }
    if (!empty($orderResult['allow_checkout']) && ($checkoutMethods['paypal'] || $checkoutMethods['card'])) {
        $checkoutToken = \Illuminate\Support\Facades\Crypt::encryptString(json_encode([
            'request_id' => $orderResult['request_id'],
            'email' => $orderResult['email'],
            'expires_at' => time() + 1800,
        ], JSON_THROW_ON_ERROR));
        print('<h3>Pay online</h3>');
        if ($checkoutMethods['paypal']) {
            print('<form method="post" action="donations.php" style="display:inline-block;margin:4px">');
            print('<input type="hidden" name="action" value="checkout"><input type="hidden" name="provider" value="paypal">');
            print('<input type="hidden" name="checkout_token" value="' . $escape($checkoutToken) . '">');
            print('<button class="btn" type="submit">Pay with PayPal</button></form>');
        }
        if ($checkoutMethods['card']) {
            print('<form method="post" action="donations.php" style="display:inline-block;margin:4px">');
            print('<input type="hidden" name="action" value="checkout"><input type="hidden" name="provider" value="stripe">');
            print('<input type="hidden" name="checkout_token" value="' . $escape($checkoutToken) . '">');
            print('<button class="btn" type="submit">Pay by credit or debit card</button></form>');
        }
    }
    print('<p><a href="login.php">Back to login</a></p>');
} elseif ($paymentResult !== null) {
    if ($paymentResult['status'] === 'paid') {
        print('<p class="text">Payment confirmed. Your account request remains pending until staff approves it.</p>');
    } elseif ($paymentResult['status'] === 'pending') {
        print('<p class="text">Payment is still processing. This page may be checked again shortly; your account remains pending staff approval.</p>');
    } elseif ($paymentResult['status'] === 'cancelled') {
        print('<p class="text">Checkout was cancelled. Your account request remains pending and unpaid.</p>');
    } else {
        print('<p class="text">Payment could not be confirmed: ' . $escape((string) ($paymentResult['message'] ?? 'Unknown payment error.')) . '</p>');
    }
    print('<p><a href="login.php">Back to login</a></p>');
} elseif (!empty($reportSubmitted)) {
    print('<p class="text">Your TXID has been sent to staff for review.</p>');
    print('<p><a href="login.php">Back to login</a></p>');
} elseif (isset($_GET['report'])) {
    print('<form method="post" action="donations.php?report=1">');
    print('<input type="hidden" name="action" value="txid">');
    print('<p><label>Username <input type="text" name="username" required autocomplete="username"></label></p>');
    print('<p><label>Email <input type="email" name="email" required autocomplete="email"></label></p>');
    print('<p><label>TXID <input type="text" name="txid" minlength="64" maxlength="64" pattern="[A-Fa-f0-9]{64}" required></label></p>');
    print('<p><button class="btn" type="submit">Send</button></p></form>');
} else {
    print('<p class="text">Create a pending account request. Configured payment addresses will appear after you order; account access requires staff approval.</p>');
    print('<form method="post" action="donations.php">');
    print('<input type="hidden" name="action" value="order">');
    print('<table border="0" cellpadding="5">');
    print('<tr><td class="rowhead">Username</td><td><input type="text" name="username" required minlength="3" maxlength="20" autocomplete="username"></td></tr>');
    print('<tr><td class="rowhead">Password</td><td><input type="password" name="password" required minlength="6" maxlength="40" autocomplete="new-password"></td></tr>');
    print('<tr><td class="rowhead">Email</td><td><input type="email" name="email" required autocomplete="email"></td></tr>');
    show_image_code();
    print('<tr><td>30 Days &mdash; 30 USD</td><td><button class="btn" type="submit" name="plan" value="30days">Order</button></td></tr>');
    print('<tr><td>Lifetime &mdash; 250 USD</td><td><button class="btn" type="submit" name="plan" value="lifetime">Order</button></td></tr>');
    print('</table></form>');
}
end_main_frame();
stdfoot();
