<?php

namespace App\Console\Commands;

use App\Services\WhatsApp\HttpWhatsAppSender;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Console\Command;

/**
 * WhatsApp API (Smartping / Pinbot) ko test karne ke liye. Hamesha HTTP se jaata hai
 * (WHATSAPP_DRIVER kuch bhi ho) aur provider ka poora jawab dikhata hai.
 *
 *   php artisan whatsapp:test                         -> sirf settings dikhao
 *   php artisan whatsapp:test --check                 -> key + phone id sahi hai? (koi message nahi jaata)
 *   php artisan whatsapp:test --templates             -> account ke saare templates aur unka status
 *   php artisan whatsapp:test --to=98XXXXXXXX --template=NAAM --lang=en
 *   php artisan whatsapp:test --to=98XXXXXXXX --template=vakaro_delivery_otp --lang=en --param=ORD1 --param=1234 --param=-
 *   php artisan whatsapp:test --to=98XXXXXXXX --dry-run   -> bhejo mat, sirf request dikhao
 */
class WhatsAppTest extends Command
{
    protected $signature = 'whatsapp:test
        {--check : Sirf key aur phone number id check karo (koi message nahi jaata)}
        {--templates : Account ke saare templates aur unka status dikhao}
        {--to= : Mobile number (10 digit, ya country code ke saath)}
        {--template=hello_world : Approved template ka naam}
        {--lang=en : Template ki language code (jaise en, en_US, hi)}
        {--param=* : Template ke placeholders, order mein (pehla, doosra ...)}
        {--otp= : OTP template ke liye: ye code body aur Copy code button dono mein jaata hai}
        {--button=* : URL button ki value (jinke link mein placeholder hai), button order mein}
        {--text= : Template ki jagah plain text (sirf tab jaata hai jab customer ne 24 ghante mein message kiya ho)}
        {--url= : Is baar ke liye WHATSAPP_API_URL ki jagah ye URL}
        {--auth= : Is baar ke liye auth style: header | bearer | query}
        {--auth-key= : header/query wale auth ka naam (default apikey)}
        {--dry-run : Kuch nahi bhejta, sirf request dikhata hai}';

    protected $description = 'WhatsApp API check karo, templates dekho, ya ek test message bhejo';

    /** Smartping error codes (docs v3) -> simple meaning */
    private const ERROR_CODES = [
        100 => 'Request mein koi parameter galat hai.',
        131009 => 'Request mein koi parameter galat hai.',
        131000 => 'Provider ki taraf se unknown error. Dobara try karo, na chale to support ko bhejo.',
        131016 => 'Service abhi available nahi hai. Thodi der baad try karo.',
        133004 => 'Service abhi available nahi hai. Thodi der baad try karo.',
        131021 => 'Bhejne wala aur paane wala number ek hi hai. Kisi doosre number par bhejo.',
        131051 => 'Ye message type support nahi hai.',
        132000 => 'Placeholders ki ginti template se match nahi karti. --templates se dekho kitne --param chahiye.',
        132001 => 'Ye template is naam/language mein nahi hai ya approved nahi hai. --templates se exact naam aur language dekho.',
        132015 => 'Template ke placeholders ki value galat hai.',
        133010 => 'Ye number WhatsApp par registered nahi hai.',
    ];

    private bool $usingTestUrl = false;

    public function handle(): int
    {
        $cfg = (array) config('whatsapp.http', []);
        foreach (['url' => 'url', 'auth' => 'auth_style', 'auth-key' => 'auth_header'] as $opt => $key) {
            if ($this->option($opt)) {
                $cfg[$key] = $this->option($opt);
            }
        }

        // App ke liye URL khaali ho to bhi test ho sake: Smartping ka standard send URL
        if (empty($cfg['url'])) {
            $cfg['url'] = $this->base($cfg).'/{phone_id}/messages';
            $this->usingTestUrl = true;
        }

        $sender = new HttpWhatsAppSender($cfg);
        $ok = $this->showSettings($cfg, $sender);

        if ($this->option('check')) {
            return $this->check($cfg, $sender);
        }

        if ($this->option('templates')) {
            return $this->templates($cfg, $sender);
        }

        $rawTo = $this->option('to');
        if (! $rawTo) {
            $this->newLine();
            $this->line('Aage kya karna hai:');
            $this->line('  1) <comment>php artisan whatsapp:test --check</comment>       key aur phone id check');
            $this->line('  2) <comment>php artisan whatsapp:test --templates</comment>   approved templates dekho');
            $this->line('  3) <comment>php artisan whatsapp:test --to=98XXXXXXXX --template=NAAM --lang=en</comment>');

            return $ok ? self::SUCCESS : self::FAILURE;
        }

        $to = WhatsAppService::normalizeNumber($rawTo);
        if (! $to) {
            $this->error("Number sahi nahi hai: {$rawTo}");

            return self::FAILURE;
        }

        foreach (['template', 'lang'] as $opt) {
            if (preg_match('/[<>]/', (string) $this->option($opt))) {
                $this->error("--{$opt} mein <...> ki jagah asli value likho. Naam aur language yaha se milenge: php artisan whatsapp:test --templates");

                return self::FAILURE;
            }
        }

        $params = (array) $this->option('param');
        $buttons = (array) $this->option('button');
        if (($otp = (string) $this->option('otp')) !== '') {
            $params = $params ?: [$otp];
            $buttons = $buttons ?: [$otp];
        }

        $payload = $this->option('text')
            ? $sender->textPayload($to, (string) $this->option('text'))
            : $sender->templatePayload($to, (string) $this->option('template'), $params, (string) $this->option('lang'), $buttons);

        $this->newLine();
        $this->info('Request');
        $this->line('POST '.$this->maskedUrl($sender->url(), $cfg));
        $this->line($this->json($payload));

        if ($this->option('dry-run')) {
            $this->newLine();
            $this->comment('--dry-run: kuch nahi bheja gaya.');

            return self::SUCCESS;
        }

        if (! $ok) {
            $this->newLine();
            $this->error('Upar ki settings poori karo, phir dobara chalao.');

            return self::FAILURE;
        }

        $result = $sender->post($payload);

        $this->newLine();
        $this->info('Provider ka jawab');
        $body = $result->raw['body'] ?? null;
        if (isset($result->raw['http_status'])) {
            $this->line('HTTP '.$result->raw['http_status']);
            $this->line(is_array($body) ? $this->json($body) : (string) $body);
        } else {
            $this->line((string) $result->error); // connection error / timeout
        }

        $this->newLine();
        if ($result->success) {
            $this->info('✓ Provider ne request accept kar li'.($result->messageId ? " (message id: {$result->messageId})" : '').'.');
            $this->line('  Phone par message aaya ya nahi check karo. Na aaye to panel ki report mein is message id ka status dekho.');
        } else {
            $this->error('✗ Fail: '.$result->error);
            $this->line('  '.$this->hint((int) ($result->raw['http_status'] ?? 0), $body));
        }

        return $result->success ? self::SUCCESS : self::FAILURE;
    }

    /** GET /getuserdetails: key sahi hai ya nahi, aur .env ke ids account se match karte hain ya nahi. */
    private function check(array $cfg, HttpWhatsAppSender $sender): int
    {
        $url = $this->base($cfg).'/getuserdetails';
        $this->newLine();
        $this->info('Account check');
        $this->line('GET '.$url);

        $res = $sender->get($url);
        if (! $res['ok']) {
            return $this->getFailed($res);
        }

        $body = is_array($res['body']) ? $res['body'] : [];
        $pick = fn (string $key) => data_get($body, "data.0.{$key}") ?? data_get($body, "data.{$key}") ?? data_get($body, $key);

        $accWaba = (string) ($pick('whatsapp_business_account_id') ?? '');
        $accPhone = (string) ($pick('phone_number_id') ?? '');
        $accNumber = (string) ($pick('wanumber') ?? '');

        if ($accWaba === '' && $accPhone === '') {
            $this->warn('Jawab aaya lekin usme WABA / phone id nahi mila. Poora jawab:');
            $this->line(is_array($res['body']) ? $this->json($res['body']) : (string) $res['body']);

            return self::FAILURE;
        }

        $match = fn (string $account, $env) => $account === '' ? '-' : ((string) $env === $account ? '✓ match' : '✗ .env mein alag hai');

        $this->table(['', 'Account (provider)', '.env se'], [
            ['WhatsApp number', $accNumber ?: '-', ''],
            ['WABA ID', $accWaba ?: '-', $match($accWaba, $cfg['waba_id'] ?? '')],
            ['Phone number ID', $accPhone ?: '-', $match($accPhone, $cfg['phone_id'] ?? '')],
        ]);

        // Jis user ki API key hai, provider uske baare mein kya batata hai (balance yahi user ka katta hai)
        $user = (array) (data_get($body, 'data.0') ?? data_get($body, 'data') ?? $body);
        $money = [];
        foreach ($user as $key => $value) {
            if (is_scalar($value) && preg_match('/user_?name|balance|credit|wallet|rate|price|currency|expir|status|type/i', (string) $key)) {
                $money[] = [$key, (string) $value];
            }
        }
        if ($money) {
            $this->line('Is API key wala user (balance isi ka katega):');
            $this->table(['Field', 'Value'], $money);
        }

        $allGood = ($accWaba === '' || (string) ($cfg['waba_id'] ?? '') === $accWaba)
            && ($accPhone === '' || (string) ($cfg['phone_id'] ?? '') === $accPhone);

        if ($allGood) {
            $this->info('✓ API key sahi hai aur ids match karti hain.');
            $this->line('  Ab: <comment>php artisan whatsapp:test --templates</comment>');

            return self::SUCCESS;
        }

        $this->error('✗ Key chal rahi hai lekin .env ki id account se match nahi karti. Upar wali "Account" value .env mein daalo.');

        return self::FAILURE;
    }

    /** GET /{waba_id}/message_templates: kaunse templates hain, approved hain ya nahi, kitne placeholders. */
    private function templates(array $cfg, HttpWhatsAppSender $sender): int
    {
        if (empty($cfg['waba_id'])) {
            $this->error('WHATSAPP_WABA_ID khaali hai.');

            return self::FAILURE;
        }

        $url = $this->base($cfg).'/'.$cfg['waba_id'].'/message_templates';
        $this->newLine();
        $this->info('Templates');
        $this->line('GET '.$url);

        $res = $sender->get($url, ['fields' => 'name,status,language,category,components', 'limit' => 100]);
        if (! $res['ok']) {
            return $this->getFailed($res);
        }

        $list = data_get($res['body'], 'data');
        if (! is_array($list)) {
            $this->warn('Jawab samajh nahi aaya. Poora jawab:');
            $this->line(is_array($res['body']) ? $this->json($res['body']) : (string) $res['body']);

            return self::FAILURE;
        }

        if ($list === []) {
            $this->warn('Is account mein abhi koi template nahi hai. Panel -> Whatsapp Templates mein banao (WHATSAPP_SETUP.md dekho).');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($list as $t) {
            [$params, $header, $buttons] = $this->describeComponents((array) ($t['components'] ?? []));
            $rows[] = [
                $t['name'] ?? '-',
                $t['language'] ?? '-',
                $t['category'] ?? '-',
                ($t['status'] ?? '-') === 'APPROVED' ? '✓ APPROVED' : ($t['status'] ?? '-'),
                $params,
                $header,
                $buttons,
            ];
        }

        $this->table(['Naam', 'Language', 'Category', 'Status', '--param kitne', 'Header', 'Buttons'], $rows);
        $this->line('Bhejne ke liye sirf APPROVED wala lo, naam aur language bilkul same:');
        $this->line('  <comment>php artisan whatsapp:test --to=98XXXXXXXX --template=NAAM --lang=LANGUAGE --param=... --param=...</comment>');

        return self::SUCCESS;
    }

    /** @return array{0: int|string, 1: string, 2: string} body placeholder count, header type, button types */
    private function describeComponents(array $components): array
    {
        $params = '-';
        $header = '-';
        $buttons = [];

        foreach ($components as $c) {
            $type = strtoupper((string) ($c['type'] ?? ''));
            if ($type === 'BODY') {
                preg_match_all('/\{\{\s*(\w+)\s*\}\}/', (string) ($c['text'] ?? ''), $m);
                $params = count(array_unique($m[1]));
            } elseif ($type === 'HEADER') {
                $header = strtoupper((string) ($c['format'] ?? 'TEXT'));
            } elseif ($type === 'BUTTONS') {
                foreach ((array) ($c['buttons'] ?? []) as $b) {
                    $type = strtoupper((string) ($b['type'] ?? '?'));
                    $url = (string) ($b['url'] ?? '');
                    if (str_contains($url, 'otp_type=') || $type === 'OTP') {
                        $type = 'OTP code (--otp)';
                    } elseif ($type === 'URL' && str_contains($url, '{{')) {
                        $type = 'URL (--button)';
                    }
                    $buttons[] = $type;
                }
            }
        }

        return [$params, $header, $buttons ? implode(', ', $buttons) : '-'];
    }

    private function getFailed(array $res): int
    {
        $this->newLine();
        $this->line($res['status'] ? 'HTTP '.$res['status'] : '');
        if ($res['body'] !== null) {
            $this->line(is_array($res['body']) ? $this->json($res['body']) : (string) $res['body']);
        }
        $this->error('✗ Fail: '.$res['error']);
        $this->line('  '.$this->hint((int) $res['status'], $res['body']));

        return self::FAILURE;
    }

    private function showSettings(array $cfg, HttpWhatsAppSender $sender): bool
    {
        $auth = $cfg['auth_style'] ?? 'header';
        $authName = $cfg['auth_header'] ?? 'apikey';
        $authLabel = match ($auth) {
            'bearer' => 'Authorization: Bearer <key>',
            'query' => "URL mein ?{$authName}=<key>",
            default => "header \"{$authName}: <key>\"",
        };

        $url = $sender->url() ?: '✗ khaali hai';
        if ($this->usingTestUrl) {
            $url .= "\n(sirf is test ke liye; app ke liye abhi set nahi)";
        }

        $rows = [
            ['Send URL', $url],
            ['WHATSAPP_API_KEY', $this->mask($cfg['token'] ?? null)],
            ['WHATSAPP_PHONE_ID', ($cfg['phone_id'] ?? '') ?: '✗ khaali hai'],
            ['WHATSAPP_WABA_ID', ($cfg['waba_id'] ?? '') ?: '✗ khaali hai'],
            ['Auth', $authLabel],
            ['WHATSAPP_DRIVER (app ke liye)', (string) config('whatsapp.driver', 'log')],
        ];

        $this->info('WhatsApp settings');
        $this->table(['Setting', 'Value'], $rows);

        if (str_contains((string) ($cfg['url'] ?? ''), '{phone_id}') && empty($cfg['phone_id'])) {
            $this->warn('URL mein {phone_id} hai lekin WHATSAPP_PHONE_ID khaali hai.');
        }

        if (config('whatsapp.driver') === 'http' && empty(config('whatsapp.http.url'))) {
            $this->warn('WHATSAPP_DRIVER=http hai lekin WHATSAPP_API_URL khaali hai: app ke daily report fail honge. Live hone tak WHATSAPP_DRIVER=log rakho.');
        }

        return ! empty($cfg['url']) && ! empty($cfg['token']) && ! empty($cfg['phone_id']);
    }

    private function hint(int $status, mixed $body = null): string
    {
        $message = strtolower((string) (data_get($body, 'error.message') ?? data_get($body, 'message') ?? ''));
        if (str_contains($message, 'balance')) {
            return "Provider keh raha hai is API key wale user ka balance kam hai.\n"
                .'  Panel mein balance dikh raha ho to bhi: wo shayad doosre user (admin) ka hai, ya is category (jaise AUTHENTICATION) ka rate set nahi hai.'."\n"
                .'  --check chala ke user dekho, aur Admin -> Manage Users / Customize Rate mein us user ka balance aur rate check karo, ya The Adi Tech support se pucho.';
        }

        $code = (int) (data_get($body, 'error.code') ?? data_get($body, 'code') ?? 0);
        if (isset(self::ERROR_CODES[$code])) {
            return "Error {$code}: ".self::ERROR_CODES[$code];
        }

        return match (true) {
            $status === 0 => 'Server tak pahunch hi nahi paaye: URL ya internet check karo.',
            in_array($status, [401, 403], true) => 'Key galat hai ya galat tareeke se ja rahi hai. Panel -> Manage API Keys se vakaro wali key dobara copy karke .env mein daalo.',
            in_array($status, [404, 405], true) => 'URL galat hai, ya WABA / phone id galat hai. --check chalao.',
            in_array($status, [400, 422], true) => 'Request ka format, template naam, language ya placeholders galat hain. Upar ka error message padho.',
            $status >= 500 => 'Provider ki taraf se error hai. Thodi der baad try karo ya support ko yahi jawab bhejo.',
            default => 'Upar ka jawab provider ke support ko bhejo.',
        };
    }

    private function base(array $cfg): string
    {
        return rtrim((string) ($cfg['base_url'] ?? 'https://partnersv1.pinbot.ai/v3'), '/');
    }

    private function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function mask(?string $value): string
    {
        if (! $value) {
            return '✗ khaali hai';
        }

        return strlen($value) <= 8 ? '****' : substr($value, 0, 4).'****'.substr($value, -2).'  ('.strlen($value).' chars)';
    }

    private function maskedUrl(?string $url, array $cfg): string
    {
        if (! $url) {
            return '(URL set nahi hai)';
        }

        return ($cfg['auth_style'] ?? 'header') === 'query'
            ? $url.(str_contains($url, '?') ? '&' : '?').($cfg['auth_header'] ?? 'apikey').'=****'
            : $url;
    }
}
