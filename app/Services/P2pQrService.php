<?php

namespace App\Services;

use App\Models\User;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Data\QRMatrix;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use GdImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class P2pQrService
{
    private const QR_PREFIX = 'ZVP2P';

    private const QR_VERSION = '1';

    private const TOKEN_TTL_SECONDS = 300;

    /** @var list<string> */
    private const BLOCKED_STATUSES = ['blocked', 'suspended', 'banned'];

    public function tokenTtlSeconds(): int
    {
        return self::TOKEN_TTL_SECONDS;
    }

    /**
     * Build the HMAC-signed QR payload for a user.
     */
    public function payloadForUser(User $user): string
    {
        if (empty($user->id) || empty($user->referral_code)) {
            throw new RuntimeException('Cannot build P2P QR payload for a user without an ID or referral code.');
        }

        $referralCode = trim((string) $user->referral_code);
        $signature = $this->signQrCore($user->id, $referralCode);

        return sprintf('%s:%s:%d:%s:%s', self::QR_PREFIX, self::QR_VERSION, $user->id, $referralCode, $signature);
    }

    /**
     * Ensure the user's PNG QR code exists on public storage and return its relative path.
     */
    public function ensureUserQr(User $user, bool $force = false): ?string
    {
        if (empty($user->id) || empty($user->referral_code)) {
            return null;
        }

        $path = $this->relativePathForUser($user);
        $disk = Storage::disk('public');
        $shouldWrite = $this->shouldWriteFiles();

        $needsRender = $force
            || $user->qr_code_path !== $path
            || ($shouldWrite && ! $disk->exists($path));

        if ($needsRender) {
            if ($shouldWrite) {
                $pngBinary = $this->renderPng($this->payloadForUser($user));
                $disk->put($path, $pngBinary);
            }

            if ($user->qr_code_path !== $path) {
                $user->forceFill(['qr_code_path' => $path])->saveQuietly();
            }
        }

        return $path;
    }

    /**
     * Return the public URL for the user's P2P QR code image.
     */
    public function qrUrlForUser(User $user): ?string
    {
        $path = $this->ensureUserQr($user);

        return $path ? asset('storage/'.$path) : null;
    }

    /**
     * Validate a scanned QR payload and return the eligible receiver user.
     *
     * @throws ValidationException
     */
    public function verifyQrPayload(string $qrData, User $sender): User
    {
        $this->assertUserNotBlocked($sender, 'qr_data', 'Your account is restricted from P2P transfers.');

        $trimmed = trim($qrData);
        $pattern = sprintf(
            '/^%s:%s:(\d+):([A-Za-z0-9\-_]+):([a-f0-9]{32})$/',
            preg_quote(self::QR_PREFIX, '/'),
            preg_quote(self::QR_VERSION, '/')
        );

        if (! preg_match($pattern, $trimmed, $matches)) {
            throw ValidationException::withMessages([
                'qr_data' => ['Invalid or unsupported P2P QR code.'],
            ]);
        }

        $receiverId = (int) $matches[1];
        $referralCode = $matches[2];
        $providedSig = $matches[3];
        $expectedSig = $this->signQrCore($receiverId, $referralCode);

        if (! hash_equals($expectedSig, $providedSig)) {
            throw ValidationException::withMessages([
                'qr_data' => ['Invalid or tampered P2P QR code.'],
            ]);
        }

        $receiver = User::query()
            ->where('id', $receiverId)
            ->where('referral_code', $referralCode)
            ->first();

        if (! $receiver) {
            throw ValidationException::withMessages([
                'qr_data' => ['Recipient account for this QR code was not found.'],
            ]);
        }

        $this->assertEligibleTransferPair($sender, $receiver, 'qr_data');

        return $receiver;
    }

    /**
     * Create a short-lived signed verification token bound to sender and receiver.
     */
    public function createVerificationToken(User $sender, User $receiver): string
    {
        $payload = [
            'sid' => $sender->id,
            'rid' => $receiver->id,
            'code' => (string) $receiver->referral_code,
            'exp' => now()->addSeconds(self::TOKEN_TTL_SECONDS)->timestamp,
        ];

        $encoded = $this->base64UrlEncode((string) json_encode($payload, JSON_THROW_ON_ERROR));
        $signature = $this->signTokenPayload($encoded);

        return $encoded.'.'.$signature;
    }

    /**
     * Resolve and verify the receiver strictly from a signed QR payload and/or verification token.
     *
     * @throws ValidationException
     */
    public function resolveReceiverForTransfer(User $sender, ?string $qrData, ?string $verificationToken): User
    {
        $qrReceiver = null;
        $tokenReceiver = null;

        if (! empty($qrData)) {
            $qrReceiver = $this->verifyQrPayload($qrData, $sender);
        }

        if (! empty($verificationToken)) {
            $tokenReceiver = $this->verifyToken($verificationToken, $sender);
        }

        if (! $qrReceiver && ! $tokenReceiver) {
            throw ValidationException::withMessages([
                'qr_data' => ['Please scan a valid recipient QR code before transferring funds.'],
            ]);
        }

        if ($qrReceiver && $tokenReceiver && $qrReceiver->id !== $tokenReceiver->id) {
            throw ValidationException::withMessages([
                'qr_data' => ['Scanned QR code does not match the verified recipient session.'],
            ]);
        }

        return $qrReceiver ?? $tokenReceiver;
    }

    /**
     * Validate a short-lived verification token and return the eligible receiver.
     *
     * @throws ValidationException
     */
    protected function verifyToken(string $token, User $sender): User
    {
        $parts = explode('.', trim($token), 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw ValidationException::withMessages([
                'verification_token' => ['Invalid QR verification token. Please scan the QR code again.'],
            ]);
        }

        [$encoded, $providedSig] = $parts;
        $expectedSig = $this->signTokenPayload($encoded);

        if (! hash_equals($expectedSig, $providedSig)) {
            throw ValidationException::withMessages([
                'verification_token' => ['Invalid or tampered QR verification token.'],
            ]);
        }

        $decoded = json_decode($this->base64UrlDecode($encoded), true);
        if (! is_array($decoded)
            || ! isset($decoded['sid'], $decoded['rid'], $decoded['code'], $decoded['exp'])) {
            throw ValidationException::withMessages([
                'verification_token' => ['Malformed QR verification token.'],
            ]);
        }

        if ((int) $decoded['sid'] !== (int) $sender->id) {
            throw ValidationException::withMessages([
                'verification_token' => ['This QR verification token does not belong to your account.'],
            ]);
        }

        if ((int) $decoded['exp'] < now()->timestamp) {
            throw ValidationException::withMessages([
                'verification_token' => ['QR verification has expired. Please scan the QR code again.'],
            ]);
        }

        $receiver = User::query()
            ->where('id', (int) $decoded['rid'])
            ->where('referral_code', (string) $decoded['code'])
            ->first();

        if (! $receiver) {
            throw ValidationException::withMessages([
                'verification_token' => ['Recipient account was not found.'],
            ]);
        }

        $this->assertEligibleTransferPair($sender, $receiver, 'verification_token');

        return $receiver;
    }

    /**
     * Ensure sender and receiver are distinct and neither is blocked.
     *
     * @throws ValidationException
     */
    public function assertEligibleTransferPair(User $sender, User $receiver, string $errorField = 'qr_data'): void
    {
        $this->assertUserNotBlocked($sender, $errorField, 'Your account is restricted from P2P transfers.');
        $this->assertUserNotBlocked($receiver, $errorField, 'Recipient account is currently unavailable for P2P transfers.');

        if ((int) $sender->id === (int) $receiver->id) {
            throw ValidationException::withMessages([
                $errorField => ['You cannot transfer funds to your own QR code.'],
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    protected function assertUserNotBlocked(User $user, string $errorField, string $message): void
    {
        if (in_array(strtolower((string) $user->status), self::BLOCKED_STATUSES, true)) {
            throw ValidationException::withMessages([
                $errorField => [$message],
            ]);
        }
    }

    protected function relativePathForUser(User $user): string
    {
        $safeCode = preg_replace('/[^A-Za-z0-9\-_]/', '', (string) $user->referral_code);

        return 'p2p_qr/'.$safeCode.'.png';
    }

    protected function renderPng(string $payload): string
    {
        $options = new QROptions([
            'outputInterface' => QRGdImagePNG::class,
            'outputBase64' => false,
            'returnResource' => true,
            'eccLevel' => EccLevel::H,
            'scale' => 10,
            'quietzoneSize' => 4,
            'imageTransparent' => false,
            'bgColor' => [255, 255, 255],
            'drawCircularModules' => true,
            'circleRadius' => 0.43,
            'keepAsSquare' => [
                QRMatrix::M_FINDER_DARK,
                QRMatrix::M_FINDER_DOT,
                QRMatrix::M_ALIGNMENT_DARK,
            ],
            'addLogoSpace' => true,
            'logoSpaceWidth' => 9,
            'logoSpaceHeight' => 9,
            'moduleValues' => [
                QRMatrix::M_FINDER_DARK => [5, 150, 105],
                QRMatrix::M_FINDER_DOT => [2, 44, 34],
                QRMatrix::M_ALIGNMENT_DARK => [13, 148, 136],
                QRMatrix::M_DATA_DARK => [6, 78, 59],
                QRMatrix::M_TIMING_DARK => [6, 78, 59],
                QRMatrix::M_FORMAT_DARK => [6, 78, 59],
                QRMatrix::M_VERSION_DARK => [6, 78, 59],
                QRMatrix::M_DARKMODULE => [6, 78, 59],
                QRMatrix::M_FINDER => [255, 255, 255],
                QRMatrix::M_DATA => [255, 255, 255],
                QRMatrix::M_ALIGNMENT => [255, 255, 255],
                QRMatrix::M_TIMING => [255, 255, 255],
                QRMatrix::M_FORMAT => [255, 255, 255],
                QRMatrix::M_VERSION => [255, 255, 255],
                QRMatrix::M_QUIETZONE => [255, 255, 255],
                QRMatrix::M_LOGO => [255, 255, 255],
                QRMatrix::M_NULL => [255, 255, 255],
            ],
        ]);

        /** @var GdImage $qrImage */
        $qrImage = (new QRCode($options))->render($payload);

        $this->overlayCenterLogo($qrImage);
        $framedImage = $this->applyBrandedFrame($qrImage);

        ob_start();
        imagepng($framedImage, null, 6);
        $pngBinary = (string) ob_get_clean();

        unset($qrImage, $framedImage);

        return $pngBinary;
    }

    protected function overlayCenterLogo(GdImage $qrImage): void
    {
        $logoPath = public_path('images/fav.png');
        if (! is_file($logoPath)) {
            return;
        }

        $logo = @imagecreatefrompng($logoPath);
        if (! $logo instanceof GdImage) {
            return;
        }

        imagealphablending($qrImage, true);

        $qrWidth = imagesx($qrImage);
        $qrHeight = imagesy($qrImage);
        $badgeSize = (int) round(min($qrWidth, $qrHeight) * 0.19);
        $badgeX = (int) round(($qrWidth - $badgeSize) / 2);
        $badgeY = (int) round(($qrHeight - $badgeSize) / 2);

        $white = imagecolorallocate($qrImage, 255, 255, 255);
        $emeraldBorder = imagecolorallocate($qrImage, 16, 185, 129);
        if ($white !== false && $emeraldBorder !== false) {
            imagefilledrectangle($qrImage, $badgeX - 3, $badgeY - 3, $badgeX + $badgeSize + 3, $badgeY + $badgeSize + 3, $emeraldBorder);
            imagefilledrectangle($qrImage, $badgeX, $badgeY, $badgeX + $badgeSize, $badgeY + $badgeSize, $white);
        }

        $padding = (int) max(4, round($badgeSize * 0.12));
        $targetSize = max(16, $badgeSize - ($padding * 2));
        $targetX = $badgeX + $padding;
        $targetY = $badgeY + $padding;

        imagecopyresampled(
            $qrImage,
            $logo,
            $targetX,
            $targetY,
            0,
            0,
            $targetSize,
            $targetSize,
            imagesx($logo),
            imagesy($logo)
        );
    }

    protected function applyBrandedFrame(GdImage $qrImage): GdImage
    {
        $qrWidth = imagesx($qrImage);
        $qrHeight = imagesy($qrImage);
        $border = 6;
        $canvasWidth = $qrWidth + ($border * 2);
        $canvasHeight = $qrHeight + ($border * 2);

        $canvas = imagecreatetruecolor($canvasWidth, $canvasHeight);
        if (! $canvas instanceof GdImage) {
            return $qrImage;
        }

        $emerald = imagecolorallocate($canvas, 5, 150, 105);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        if ($emerald === false || $white === false) {
            return $qrImage;
        }

        imagefilledrectangle($canvas, 0, 0, $canvasWidth, $canvasHeight, $emerald);
        imagefilledrectangle($canvas, $border, $border, $canvasWidth - $border - 1, $canvasHeight - $border - 1, $white);
        imagecopy($canvas, $qrImage, $border, $border, 0, 0, $qrWidth, $qrHeight);

        return $canvas;
    }

    protected function shouldWriteFiles(): bool
    {
        if (! app()->runningUnitTests()) {
            return true;
        }

        $root = str_replace(['/', '\\'], '/', (string) Storage::disk('public')->path(''));

        return str_contains($root, 'framework/testing');
    }

    protected function signQrCore(int $userId, string $referralCode): string
    {
        $data = sprintf('zivopay-p2p-qr|v%s|%d|%s', self::QR_VERSION, $userId, $referralCode);

        return substr(hash_hmac('sha256', $data, $this->signingKey()), 0, 32);
    }

    protected function signTokenPayload(string $encodedPayload): string
    {
        return hash_hmac('sha256', 'zivopay-p2p-token|'.$encodedPayload, $this->signingKey());
    }

    protected function signingKey(): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new RuntimeException('Application key is not configured for P2P QR signing.');
        }

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            if ($decoded !== false) {
                return $decoded;
            }
        }

        return $key;
    }

    protected function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    protected function base64UrlDecode(string $value): string
    {
        $remainder = strlen($value) % 4;
        if ($remainder > 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }
}
