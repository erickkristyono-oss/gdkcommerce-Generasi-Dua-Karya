<?php
declare(strict_types=1);

namespace Payment;

use Db;
use HttpError;

/**
 * iFortepay (MC Payment) — Payment Page API v2.
 * Dokumentasi: https://developer.mcpayment.id/ (bagian "Payment Gateway → Payment Page")
 *
 * Alur:
 *  1. create()      → POST /payment-page/payment, dapat payment_url + transaction_id.
 *                     Pelanggan diarahkan ke payment_url dan memilih/menyelesaikan pembayaran di sana.
 *  2. parseCallback → iFortepay POST ke api/payment/callback.php dengan header mcp-signature.
 *  3. checkStatus() → GET /payment-page/payment/{transaction_id} (cadangan bila callback tidak masuk).
 *
 * Keamanan (sesuai dokumentasi):
 *  - Authorization   : "Basic " + base64(merchant_id + ":" + secret_unbound_id)
 *  - x-req-signature : sha256(hash_key + external_id + order_id)
 *  - mcp-signature   : sha256(transaction_id + x-req-signature [+ sub_merchant_id])
 */
final class IfortepayPayment implements PaymentInterface
{
    private const BASE_URL = [
        // Domain baru sejak migrasi iFortepay (dulu api-stage/api-live.mcpayment.id).
        // Bisa ditimpa lewat config payment.ifortepay.base_url.
        'staging'    => 'https://api-stage.ifortepay.id',
        // Production dipastikan lewat https://api.ifortepay.id (api-live.* diblokir Cloudflare).
        'production' => 'https://api.ifortepay.id',
    ];

    private string $merchantId;
    private string $secret;
    private string $hashKey;
    private string $subMerchantId;
    private string $baseUrl;
    private int $timeout;

    public function __construct(array $cfg)
    {
        foreach (['merchant_id', 'secret_unbound_id', 'hash_key'] as $k) {
            $v = (string)($cfg[$k] ?? '');
            if ($v === '' || str_starts_with($v, 'GANTI_')) throw new \RuntimeException("payment.ifortepay.{$k} belum diatur.");
        }
        $this->merchantId    = (string)$cfg['merchant_id'];
        $this->secret        = (string)$cfg['secret_unbound_id'];
        $this->hashKey       = (string)$cfg['hash_key'];
        $this->subMerchantId = (string)($cfg['sub_merchant_id'] ?? '');
        $env = ($cfg['environment'] ?? 'staging') === 'production' ? 'production' : 'staging';
        $this->baseUrl = rtrim((string)($cfg['base_url'] ?? self::BASE_URL[$env]), '/');
        $this->timeout = (int)($cfg['timeout'] ?? 30);
    }

    public function name(): string
    {
        return 'ifortepay';
    }

    public function create(array $order, array $method, array $user): array
    {
        $channels = $method['channels'] ?? null;
        if (!is_array($channels) || !$channels) {
            throw new \RuntimeException("Metode pembayaran {$method['id']} belum punya 'channels' untuk iFortepay.");
        }

        // iFortepay: minimal 10 menit.
        $minutes = max(10, (int)config('payment.expiry_minutes', 60));
        $orderId = self::orderId((string)$order['invoice']);
        // external_id unik per permintaan (boleh alfanumerik dan - _ .)
        $externalId = $orderId . '-' . strtoupper(bin2hex(random_bytes(4)));
        $base = rtrim((string)config('app.url'), '/');
        $back = $base . '/pembayaran.html?invoice=' . rawurlencode((string)$order['invoice']);

        $payload = [
            'order_id'    => $orderId,
            'external_id' => $externalId,
            'amount'      => (int)$order['total'],
            'description' => mb_substr(trim(($order['brand_name'] ?? '') . ' ' . ($order['product_name'] ?? '')) ?: 'Pembayaran ' . $order['invoice'], 0, 255),
            'customer_details' => [
                'full_name'     => self::fullName((string)($user['name'] ?? '')),
                'email'         => (string)$user['email'],
                'phone'         => self::phone((string)($user['phone'] ?? '')),
                'address'       => 'Indonesia',
                'is_email_show' => false,
                'is_phone_show' => false,
            ],
            'selected_channels' => array_values(array_map([self::class, 'channel'], $channels)),
            // Wajib ISO 8601 UTC ("Z") dengan milidetik, mis. 2026-12-24T04:58:41.000Z
            'expired_time'         => gmdate('Y-m-d\\TH:i:s.000\\Z', time() + $minutes * 60),
            'save_card'            => false,
            'callback_url'         => $base . '/api/payment/callback.php',
            'success_redirect_url' => $back,
            'failed_redirect_url'  => $back,
        ];
        if ($contact = config('payment.ifortepay.contact_us')) $payload['contact_us'] = $contact;

        $res = $this->call('POST', '/payment-page/payment', $payload, $this->reqSignature($externalId, $orderId), 'create', (int)$order['id']);
        $data = $res['data'] ?? null;
        if (($res['response_code'] ?? '') !== '00' || !is_array($data) || empty($data['payment_url']) || empty($data['transaction_id'])) {
            $msg = is_string($res['response_message'] ?? null) ? $res['response_message'] : 'tidak ada respons';
            throw new HttpError('Gagal membuat tagihan pembayaran (' . $msg . '). Silakan coba lagi.', 502);
        }

        $exp = !empty($data['expired_time']) ? strtotime((string)$data['expired_time']) : false;
        return [
            'reference'  => (string)$data['transaction_id'],
            'pay_code'   => null,
            'pay_qr'     => null,
            'pay_url'    => (string)$data['payment_url'],
            'expired_at' => date('Y-m-d H:i:s', $exp ?: time() + $minutes * 60),
        ];
    }

    public function parseCallback(string $rawBody, array $headers): array
    {
        $d = json_decode($rawBody, true);
        if (!is_array($d) || empty($d['transaction_id']) || empty($d['order_id']) || empty($d['external_id'])) {
            throw new HttpError('Payload callback tidak valid.', 400);
        }
        $sig = $headers['mcp-signature'] ?? '';
        $expected = $this->callbackSignature((string)$d['transaction_id'], (string)$d['external_id'], (string)$d['order_id']);
        if (!is_string($sig) || !hash_equals($expected, strtolower($sig))) {
            throw new HttpError('Signature callback tidak valid.', 403);
        }
        return $this->normalize($d);
    }

    public function checkStatus(array $order): ?array
    {
        if (empty($order['pay_reference'])) return null;
        $res = $this->call('GET', '/payment-page/payment/' . rawurlencode((string)$order['pay_reference']), null, null, 'status', (int)$order['id']);
        $d = isset($res['data']) && is_array($res['data']) ? $res['data'] : $res;
        if (empty($d['transaction_id']) || empty($d['transaction_status'])) return null;
        if ((string)$d['transaction_id'] !== (string)$order['pay_reference']) return null;
        return $this->normalize($d);
    }

    /* ----------------------------------------------------------------- */

    private function normalize(array $d): array
    {
        $raw = strtoupper((string)($d['transaction_status'] ?? ''));
        // FAILED dikirim untuk SETIAP percobaan bayar yang gagal — pelanggan masih boleh mencoba lagi,
        // jadi pesanan tetap menunggu. Status akhir gagal dikirim sebagai EXPIRED.
        $status = match ($raw) {
            'SUCCESS', 'PAID' => 'PAID',
            'EXPIRED', 'CANCELED', 'VOID' => 'EXPIRED',
            default => 'PENDING',
        };
        return [
            'reference' => (string)$d['transaction_id'],
            'invoice'   => null,
            'status'    => $status,
            'amount'    => (int)round((float)($d['amount'] ?? 0)),
        ];
    }

    private function reqSignature(string $externalId, string $orderId): string
    {
        return hash('sha256', $this->hashKey . $externalId . $orderId);
    }

    private function callbackSignature(string $transactionId, string $externalId, string $orderId): string
    {
        return hash('sha256', $transactionId . $this->reqSignature($externalId, $orderId) . $this->subMerchantId);
    }

    private function call(string $httpMethod, string $path, ?array $payload, ?string $signature, string $action, ?int $orderId): array
    {
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Basic ' . base64_encode($this->merchantId . ':' . $this->secret),
            'x-version: v3',
        ];
        if ($signature !== null) $headers[] = 'x-req-signature: ' . $signature;
        if ($this->subMerchantId !== '') $headers[] = 'sub-merchant-id: ' . $this->subMerchantId;

        $ch = curl_init($this->baseUrl . $path);
        $opts = [
            CURLOPT_CUSTOMREQUEST  => $httpMethod,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            // iFortepay memakai whitelist IP (Cloudflare). Paksa IPv4 agar IP keluar server konsisten
            // dengan IP yang didaftarkan — tanpa ini hosting bisa keluar lewat IPv6 dan diblokir 403.
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        ];
        if ($payload !== null) $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        unset($ch);

        $logReq = ['method' => $httpMethod, 'path' => $path, 'body' => $payload]; // tanpa Authorization / signature
        if ($body === false || $body === '') {
            Db::log('ifortepay', $action, $orderId, $logReq, 'NETWORK ERROR: ' . $err, $code ?: null);
            return [];
        }
        Db::log('ifortepay', $action, $orderId, $logReq, $body, $code);
        $json = json_decode($body, true);
        return is_array($json) ? $json : [];
    }

    /** order_id: maks 25 karakter, hanya alfanumerik dan '-'. */
    private static function orderId(string $invoice): string
    {
        return substr(preg_replace('/[^A-Za-z0-9-]/', '', $invoice), 0, 25);
    }

    /** full_name: hanya huruf dan '-' (spasi dipertahankan), maks 100. */
    private static function fullName(string $name): string
    {
        $n = trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Za-z\s-]/', '', $name)));
        return $n !== '' ? mb_substr($n, 0, 100) : 'Pelanggan GDK';
    }

    private static function phone(string $phone): string
    {
        return substr(preg_replace('/[^0-9+]/', '', $phone), 0, 20);
    }

    /** Lengkapi kolom wajib channel VA (payment_system & is_multi_use). */
    private static function channel($c): array
    {
        if (is_string($c)) $c = ['channel' => $c];
        $c['channel'] = strtoupper((string)$c['channel']);
        if ($c['channel'] === 'VA') {
            $c += ['payment_system' => 'CLOSED', 'is_multi_use' => false];
        }
        return $c;
    }
}
