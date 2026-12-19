<?php
declare(strict_types=1);
session_start();

// File storage (MySQL hata diya gaya hai)
const NUMBERS_FILE = __DIR__ . '/number.txt';

// Humsafar API endpoints
const API_SEND_OTP_URL = 'https://gpimerahumsafarapi.almonds.ai/api/auth/send-otp';
const API_VERIFY_OTP_URL = 'https://gpimerahumsafarapi.almonds.ai/api/auth/verify-otp';
const API_UPI_SEND_OTP_URL = 'https://gpimerahumsafarapi.almonds.ai/api/user/upi/send-otp';
const API_UPI_UPDATE_URL = 'https://gpimerahumsafarapi.almonds.ai/api/user/upi';

const JK_LOCATIONS = [
    ['latitude' => 34.0837, 'longitude' => 74.7973, 'state' => 'Jammu and Kashmir'],
    ['latitude' => 32.7266, 'longitude' => 74.8570, 'state' => 'Jammu and Kashmir'],
];

function humsafar_api_request(string $method, string $url, array $payload, string $token = ''): array
{
    $headers = [
        'sec-ch-ua-platform: "Android"',
        'user-agent: Mozilla/5.0 (Linux; Android 15; motorola edge 40 neo Build/V1TMS35H.3-45-3-2-9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.8154.58 Mobile Safari/537.36',
        'sec-ch-ua: "Android WebView";v="159", "Not/A)Brand";v="8", "Chromium";v="159"',
        'content-type: application/json',
        'sec-ch-ua-mobile: ?1',
        'accept: */*',
        'origin: https://humsafardiary.com',
        'x-requested-with: mark.via.gp',
        'referer: https://humsafardiary.com/',
    ];
    if ($token !== '') {
        $headers[] = 'authorization: Bearer ' . $token;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES),
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
    ]);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        return [0, $err, null];
    }
    $decoded = json_decode($raw, true);
    return [$status, trim($raw), is_array($decoded) ? $decoded : null];
}

function extract_api_token(?array $data): string
{
    if (!is_array($data)) {
        return '';
    }
    if (!empty($data['data']['token']) && is_string($data['data']['token'])) {
        return trim($data['data']['token']);
    }
    if (!empty($data['token']) && is_string($data['token'])) {
        return trim($data['token']);
    }
    return '';
}

function extract_upi_id(?array $data): string
{
    if (!is_array($data)) {
        return '';
    }
    $candidates = [
        $data['data']['user']['upiId'] ?? null,
        $data['data']['user']['upi_id'] ?? null,
        $data['data']['user']['upi'] ?? null,
        $data['data']['upiId'] ?? null,
        $data['data']['upi_id'] ?? null,
        $data['data']['upi'] ?? null,
        $data['user']['upiId'] ?? null,
        $data['user']['upi_id'] ?? null,
        $data['user']['upi'] ?? null,
        $data['upiId'] ?? null,
        $data['upi_id'] ?? null,
        $data['upi'] ?? null,
    ];
    foreach ($candidates as $val) {
        if (is_string($val)) {
            $trimmed = trim($val);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }
    }
    return '';
}

function is_explicitly_unverified(?array $data): bool
{
    if (!is_array($data)) {
        return false;
    }
    if (array_key_exists('isAlreadyVerified', $data) && $data['isAlreadyVerified'] === false) {
        return true;
    }
    if (
        isset($data['data'])
        && is_array($data['data'])
        && array_key_exists('isAlreadyVerified', $data['data'])
        && $data['data']['isAlreadyVerified'] === false
    ) {
        return true;
    }
    return false;
}

function is_already_registered_api(?array $data, string $raw): bool
{
    if (is_explicitly_unverified($data)) {
        return false;
    }
    if (is_array($data)) {
        if (($data['isAlreadyVerified'] ?? null) === true || ($data['alreadyRegistered'] ?? null) === true) {
            return true;
        }
        $msg = strtolower((string)($data['message'] ?? '') . ' ' . (string)($data['msg'] ?? ''));
        foreach (['already registered', 'already verified', 'already exists'] as $needle) {
            if (str_contains($msg, $needle)) {
                return true;
            }
        }
    }
    $low = strtolower($raw);
    return str_contains($low, 'already registered') || str_contains($low, 'already verified');
}

function get_numbers_file_path(): string
{
    // Local/Alwaysdata par __DIR__/number.txt use hoga; Vercel jaise read-only host par /tmp fallback
    if (is_writable(__DIR__) || (!file_exists(NUMBERS_FILE) && is_writable(dirname(NUMBERS_FILE)))) {
        return NUMBERS_FILE;
    }
    return '/tmp/number.txt';
}

function load_saved_numbers(): array
{
    $path = get_numbers_file_path();
    if (!file_exists($path)) {
        return [];
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return [];
    }
    $out = [];
    foreach ($lines as $line) {
        $parts = explode('|', trim($line), 3);
        $mobile = trim($parts[0] ?? '');
        if ($mobile === '') {
            continue;
        }
        $out[$mobile] = [
            'token' => trim($parts[1] ?? ''),
            'upi' => trim($parts[2] ?? ''),
        ];
    }
    return $out;
}

function save_number_to_file(string $mobile, string $token = '', string $upi = ''): void
{
    $path = get_numbers_file_path();
    $records = load_saved_numbers();

    $existing = $records[$mobile] ?? ['token' => '', 'upi' => ''];
    $records[$mobile] = [
        'token' => $token !== '' ? $token : $existing['token'],
        'upi' => $upi !== '' ? $upi : $existing['upi'],
    ];

    $lines = [];
    foreach ($records as $num => $info) {
        $lines[] = $num . '|' . $info['token'] . '|' . $info['upi'];
    }
    file_put_contents($path, implode(PHP_EOL, $lines) . PHP_EOL, LOCK_EX);
}

function get_saved_token(string $mobile): string
{
    $records = load_saved_numbers();
    return $records[$mobile]['token'] ?? '';
}

function is_mobile_already_in_file(string $mobile): bool
{
    $records = load_saved_numbers();
    return isset($records[$mobile]);
}

function format_upi_status(string $upiId): string
{
    return $upiId !== '' ? 'Linked UPI: ' . $upiId : 'UPI not linked';
}

function format_cashback_upi_message(string $upiId): string
{
    return $upiId !== ''
        ? 'Your cashback will be credit in this UPI: ' . $upiId
        : 'UPI not linked';
}

$bannerType = ''; // 'success' | 'error'
$bannerTitle = '';
$bannerSub = '';
$upiMessage = '';
$step = 'number'; // 'number' | 'otp' | 'upi_form' | 'upi_otp'
$pendingMobile = $_SESSION['pending_mobile'] ?? '';
$authMobile = $_SESSION['auth_mobile'] ?? '';
$pendingUpiId = $_SESSION['pending_upi_id'] ?? '';
$currentUpi = $_SESSION['current_upi'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $locIdx = (int)($_SESSION['jk_loc_idx'] ?? 0) % count(JK_LOCATIONS);
    $loc = JK_LOCATIONS[$locIdx];
    $_SESSION['jk_loc_idx'] = $locIdx + 1;

    if ($action === 'send_otp') {
        $mobile = preg_replace('/\D+/', '', $_POST['mobile'] ?? '');
        if (strlen($mobile) === 12 && str_starts_with($mobile, '91')) {
            $mobile = substr($mobile, 2);
        } elseif (strlen($mobile) === 11 && str_starts_with($mobile, '0')) {
            $mobile = substr($mobile, 1);
        }

        if (!preg_match('/^[6-9]\d{9}$/', $mobile)) {
            $bannerType = 'error';
            $bannerTitle = 'Invalid mobile number';
            $bannerSub = 'Enter a valid 10-digit mobile number.';
            $step = 'number';
        } else {
            [$status, $raw, $parsed] = humsafar_api_request('POST', API_SEND_OTP_URL, [
                'mobileNumber' => $mobile,
                'acceptTnC' => true,
                'latitude' => $loc['latitude'],
                'longitude' => $loc['longitude'],
                'state' => $loc['state'],
            ]);

            $token = extract_api_token($parsed);
            $upiId = extract_upi_id($parsed);
            $unverified = is_explicitly_unverified($parsed);
            $alreadyInFile = is_mobile_already_in_file($mobile);
            $alreadyRegistered = (!$unverified) && (
                $alreadyInFile
                || ($status === 200 && $token !== '')
                || is_already_registered_api($parsed, $raw)
            );

            if ($alreadyRegistered) {
                $finalToken = $token !== '' ? $token : get_saved_token($mobile);
                save_number_to_file($mobile, $finalToken, $upiId);
                unset($_SESSION['pending_mobile'], $_SESSION['pending_upi_id']);
                $_SESSION['auth_mobile'] = $mobile;
                $_SESSION['auth_token'] = $finalToken;
                $_SESSION['current_upi'] = $upiId;
                $authMobile = $mobile;
                $currentUpi = $upiId;
                $step = 'upi_form';
                $bannerType = 'success';
                $bannerTitle = 'Already registered';
                $bannerSub = 'Mobile: ' . $mobile;
                $upiMessage = format_upi_status($upiId);
            } elseif ($status === 200 || (is_array($parsed) && ($parsed['success'] ?? null) === true)) {
                $_SESSION['pending_mobile'] = $mobile;
                $pendingMobile = $mobile;
                $step = 'otp';
                $bannerType = 'success';
                $bannerTitle = 'OTP sent';
                $bannerSub = 'Enter the OTP sent to ' . $mobile;
            } else {
                $bannerType = 'error';
                $bannerTitle = 'Unable to send OTP';
                $bannerSub = 'Please try again.';
                $step = 'number';
            }
        }
    } elseif ($action === 'verify_otp') {
        $otp = trim($_POST['otp'] ?? '');
        $mobile = $_SESSION['pending_mobile'] ?? '';

        if ($mobile === '' || !preg_match('/^[6-9]\d{9}$/', $mobile)) {
            $bannerType = 'error';
            $bannerTitle = 'Session expired';
            $bannerSub = 'Enter your mobile number again.';
            $step = 'number';
        } elseif ($otp === '') {
            $bannerType = 'error';
            $bannerTitle = 'OTP required';
            $bannerSub = 'Enter the OTP to complete registration.';
            $step = 'otp';
            $pendingMobile = $mobile;
        } else {
            [$status, $raw, $parsed] = humsafar_api_request('POST', API_VERIFY_OTP_URL, [
                'mobileNumber' => $mobile,
                'otp' => $otp,
                'latitude' => $loc['latitude'],
                'longitude' => $loc['longitude'],
                'state' => $loc['state'],
            ]);

            $token = extract_api_token($parsed);
            $upiId = extract_upi_id($parsed);
            $verified = $status === 200 && (
                $token !== ''
                || (is_array($parsed) && ($parsed['success'] ?? false) !== false)
            );

            if ($verified) {
                $finalToken = $token !== '' ? $token : get_saved_token($mobile);
                save_number_to_file($mobile, $finalToken, $upiId);
                unset($_SESSION['pending_mobile'], $_SESSION['pending_upi_id']);
                $_SESSION['auth_mobile'] = $mobile;
                $_SESSION['auth_token'] = $finalToken;
                $_SESSION['current_upi'] = $upiId;
                $authMobile = $mobile;
                $currentUpi = $upiId;
                $step = 'upi_form';
                $bannerType = 'success';
                $bannerTitle = 'Logged in';
                $bannerSub = 'Mobile: ' . $mobile;
                $upiMessage = format_upi_status($upiId);
            } else {
                $bannerType = 'error';
                $bannerTitle = 'Invalid OTP';
                $bannerSub = 'Please enter the correct OTP.';
                $step = 'otp';
                $pendingMobile = $mobile;
            }
        }
    } elseif ($action === 'send_upi_otp') {
        $newUpi = trim($_POST['upi_id'] ?? '');
        $mobile = $_SESSION['auth_mobile'] ?? '';
        $token = $_SESSION['auth_token'] ?? '';
        if ($token === '' && $mobile !== '') {
            $token = get_saved_token($mobile);
            $_SESSION['auth_token'] = $token;
        }

        if ($mobile === '' || $token === '') {
            $bannerType = 'error';
            $bannerTitle = 'Session expired';
            $bannerSub = 'Enter your mobile number again.';
            $step = 'number';
        } elseif ($newUpi === '' || !str_contains($newUpi, '@')) {
            $bannerType = 'error';
            $bannerTitle = 'Invalid UPI ID';
            $bannerSub = 'Please enter a valid UPI ID.';
            $step = 'upi_form';
            $upiMessage = format_upi_status($currentUpi);
        } else {
            [$status, $raw, $parsed] = humsafar_api_request(
                'POST',
                API_UPI_SEND_OTP_URL,
                ['mobileNumber' => $mobile],
                $token
            );

            if ($status === 200 || (is_array($parsed) && ($parsed['success'] ?? null) === true)) {
                $_SESSION['pending_upi_id'] = $newUpi;
                $pendingUpiId = $newUpi;
                $step = 'upi_otp';
                $bannerType = 'success';
                $bannerTitle = 'OTP sent';
                $bannerSub = 'Enter the OTP to update your UPI to ' . $newUpi;
            } else {
                $bannerType = 'error';
                $bannerTitle = 'Unable to send OTP';
                $bannerSub = 'Please try again.';
                $step = 'upi_form';
                $upiMessage = format_upi_status($currentUpi);
            }
        }
    } elseif ($action === 'verify_upi_otp') {
        $upiOtp = trim($_POST['upi_otp'] ?? '');
        $mobile = $_SESSION['auth_mobile'] ?? '';
        $token = $_SESSION['auth_token'] ?? '';
        $newUpi = $_SESSION['pending_upi_id'] ?? '';

        if ($mobile === '' || $token === '' || $newUpi === '') {
            $bannerType = 'error';
            $bannerTitle = 'Session expired';
            $bannerSub = 'Enter your mobile number again.';
            $step = 'number';
        } elseif ($upiOtp === '') {
            $bannerType = 'error';
            $bannerTitle = 'OTP required';
            $bannerSub = 'Enter the OTP to update your UPI.';
            $step = 'upi_otp';
            $pendingUpiId = $newUpi;
        } else {
            [$status, $raw, $parsed] = humsafar_api_request(
                'PUT',
                API_UPI_UPDATE_URL,
                ['newUpiId' => $newUpi, 'otp' => $upiOtp],
                $token
            );

            $ok = $status === 200 && (!is_array($parsed) || ($parsed['success'] ?? true) !== false);
            if ($ok) {
                $savedUpi = extract_upi_id($parsed);
                if ($savedUpi === '') {
                    $savedUpi = $newUpi;
                }
                save_number_to_file($mobile, $token, $savedUpi);
                $_SESSION['current_upi'] = $savedUpi;
                unset($_SESSION['pending_upi_id']);
                $currentUpi = $savedUpi;
                $step = 'upi_form';
                $bannerType = 'success';
                $bannerTitle = 'UPI updated';
                $bannerSub = 'Your cashback will be credit within 24 hour';
                $upiMessage = format_cashback_upi_message($savedUpi);
            } else {
                $bannerType = 'error';
                $bannerTitle = 'Invalid OTP';
                $bannerSub = 'Please enter the correct OTP.';
                $step = 'upi_otp';
                $pendingUpiId = $newUpi;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Register</title>
  <style>
    * { box-sizing: border-box; }
    body {
      margin: 0;
      min-height: 100vh;
      background: #ffffff;
      color: #111827;
      font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif;
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 20px;
    }
    .card {
      width: 100%;
      max-width: 390px;
      background: #ffffff;
      border: 1px solid #e5e7eb;
      border-radius: 14px;
      padding: 24px;
      box-shadow: 0 10px 25px rgba(0, 0, 0, 0.05);
    }
    h1 {
      margin: 0 0 18px;
      font-size: 22px;
      text-align: center;
    }
    .tg-link {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      width: 100%;
      margin: 14px 0 0;
      padding: 11px 14px;
      border-radius: 10px;
      background: #e0f2fe;
      color: #0284c7;
      text-decoration: none;
      font-size: 14px;
      font-weight: 600;
      border: 1px solid #bae6fd;
    }
    .tg-link:hover { background: #bae6fd; }
    .tg-link svg {
      width: 18px;
      height: 18px;
      fill: #0284c7;
      flex-shrink: 0;
    }
    .banner-success {
      background: #16a34a;
      color: #ffffff;
      padding: 14px 16px;
      border-radius: 10px;
      margin-bottom: 16px;
      font-weight: 600;
    }
    .banner-success .sub {
      margin-top: 4px;
      font-size: 14px;
      font-weight: 500;
    }
    .banner-success .upi-box {
      margin-top: 8px;
      padding: 8px 10px;
      border-radius: 8px;
      background: rgba(255, 255, 255, 0.18);
      font-size: 13px;
      font-weight: 600;
      word-break: break-word;
    }
    .banner-error {
      background: #dc2626;
      color: #ffffff;
      padding: 12px 14px;
      border-radius: 10px;
      margin-bottom: 16px;
      font-weight: 600;
    }
    .banner-error .sub {
      margin-top: 3px;
      font-size: 13px;
      font-weight: 400;
    }
    label {
      display: block;
      font-size: 14px;
      font-weight: 600;
      margin-bottom: 6px;
    }
    .upi-note {
      margin: 10px 0 0;
      font-size: 12px;
      color: #6b7280;
      text-align: center;
      font-weight: 500;
    }
    input[type="tel"],
    input[type="text"] {
      width: 100%;
      padding: 12px 14px;
      border: 1px solid #d1d5db;
      border-radius: 10px;
      font-size: 16px;
      background: #ffffff;
      color: #111827;
      margin-bottom: 14px;
    }
    input:focus {
      outline: none;
      border-color: #16a34a;
    }
    button {
      width: 100%;
      padding: 12px 16px;
      border: 0;
      border-radius: 10px;
      background: #16a34a;
      color: #ffffff;
      font-size: 16px;
      font-weight: 600;
      cursor: pointer;
    }
    button:hover { background: #15803d; }
  </style>
</head>
<body>
  <div class="card">
    <h1>Register</h1>

    <?php if ($bannerType === 'success'): ?>
      <div class="banner-success">
        <div><?= htmlspecialchars($bannerTitle, ENT_QUOTES, 'UTF-8') ?></div>
        <?php if ($bannerSub !== ''): ?>
          <div class="sub"><?= htmlspecialchars($bannerSub, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
        <?php if ($upiMessage !== ''): ?>
          <div class="upi-box"><?= htmlspecialchars($upiMessage, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
      </div>
    <?php elseif ($bannerType === 'error'): ?>
      <div class="banner-error">
        <div><?= htmlspecialchars($bannerTitle, ENT_QUOTES, 'UTF-8') ?></div>
        <?php if ($bannerSub !== ''): ?>
          <div class="sub"><?= htmlspecialchars($bannerSub, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <?php if ($step === 'otp'): ?>
      <form method="post">
        <input type="hidden" name="action" value="verify_otp" />
        <label for="otp">OTP (<?= htmlspecialchars($pendingMobile, ENT_QUOTES, 'UTF-8') ?>)</label>
        <input
          id="otp"
          type="text"
          name="otp"
          inputmode="numeric"
          maxlength="6"
          placeholder="6-digit OTP"
          required
          autofocus
        />
        <button type="submit">Verify OTP</button>
      </form>
    <?php elseif ($step === 'upi_form'): ?>
      <form method="post">
        <input type="hidden" name="action" value="send_upi_otp" />
        <label for="upi_id">Update your UPI</label>
        <input
          id="upi_id"
          type="text"
          name="upi_id"
          placeholder="Enter UPI ID (e.g. name@upi)"
          required
          autofocus
        />
        <button type="submit">Submit</button>
        <p class="upi-note">You can update your UPI only 1 time</p>
      </form>
    <?php elseif ($step === 'upi_otp'): ?>
      <form method="post">
        <input type="hidden" name="action" value="verify_upi_otp" />
        <label for="upi_otp">Enter OTP to update UPI (<?= htmlspecialchars($pendingUpiId, ENT_QUOTES, 'UTF-8') ?>)</label>
        <input
          id="upi_otp"
          type="text"
          name="upi_otp"
          inputmode="numeric"
          maxlength="6"
          placeholder="6-digit OTP"
          required
          autofocus
        />
        <button type="submit">Verify OTP</button>
        <p class="upi-note">You can update your UPI only 1 time</p>
      </form>
    <?php else: ?>
      <form method="post">
        <input type="hidden" name="action" value="send_otp" />
        <label for="mobile">Mobile Number</label>
        <input
          id="mobile"
          type="tel"
          name="mobile"
          inputmode="numeric"
          maxlength="12"
          placeholder="10-digit mobile number"
          required
          autofocus
        />
        <button type="submit">Send OTP</button>
      </form>
    <?php endif; ?>

    <a class="tg-link" href="https://t.me/mahak_tricks" target="_blank" rel="noopener noreferrer">
      <svg viewBox="0 0 24 24" aria-hidden="true">
        <path d="M9.78 18.65l.28-4.23 7.68-6.92c.34-.31-.07-.46-.52-.19L7.74 13.3 3.64 12c-.88-.25-.89-.86.2-1.3l15.97-6.16c.73-.33 1.43.18 1.15 1.3l-2.72 12.81c-.19.91-.74 1.13-1.5.71L12.6 16.3l-1.99 1.93c-.23.23-.42.42-.83.42z"/>
      </svg>
      Join Telegram
    </a>
  </div>
</body>
</html>
