<?php

use Elcreator\aFina\BuyerMail\PackageMails;
use Elcreator\aFina\BuyerMail\SiteHtmlMail;
use Elcreator\aFina\Delivery\RetryableIntegrationException;
use Elcreator\aFina\Privacy\ErasurePepper;
use Elcreator\aVoucher\Console\RecipientEraseCommand;
use Elcreator\aVoucher\Delivery\AfinaMails;
use Elcreator\aVoucher\Delivery\EvoMailer;
use Elcreator\aVoucher\Delivery\MailerInterface;
use Elcreator\aVoucher\Manager\ManagerActions;
use Elcreator\aVoucher\Privacy\RecipientData;
use Elcreator\aVoucher\Privacy\SubjectListener;
use Illuminate\Support\Facades\DB;
use Psr\Log\AbstractLogger;
use Symfony\Component\Console\Tester\CommandTester;

/** Gift card e-mails through aFina's transport and log (aFina with PackageMails). */

// The kernel's own mail server fakes are needed too.
$noPackageMails = fn (): bool => !class_exists(PackageMails::class) || !is_file(AVOUCHER_AFINA_PATH . '/tests/buyermail.php');

if (!$noPackageMails()) {
    defined('EVO_MANAGER_PATH') || define('EVO_MANAGER_PATH', AVOUCHER_TEST_ROOT . '/manager/');
    defined('EVO_SANITIZE_SEED') || define('EVO_SANITIZE_SEED', 'sanitize_seed_test');
    require_once AVOUCHER_AFINA_PATH . '/tests/buyermail.php';
}

beforeEach(function () use ($noPackageMails) {
    $this->app = avoucherBoot();
    $this->pepper = getenv('AFINA_ERASURE_PEPPER');
    putenv('AFINA_ERASURE_PEPPER=' . base64_encode(str_repeat('p', 32)));

    if ($noPackageMails()) {
        return;
    }

    $this->cms = new AfinaMailCms();
    $this->log = new class extends AbstractLogger {
        /** @var list<string> */
        public array $lines = [];

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->lines[] = "{$level} {$message} " . json_encode($context);
        }
    };
    $this->app->instance(MailerInterface::class, new EvoMailer());
    $this->app->instance(PackageMails::class, new PackageMails(new SiteHtmlMail(fn () => $this->cms), $this->log));
});

afterEach(function () {
    putenv($this->pepper === false ? 'AFINA_ERASURE_PEPPER' : "AFINA_ERASURE_PEPPER={$this->pepper}");
});

function avoucherMailRows(): array
{
    return DB::table(PackageMails::TABLE)->orderBy('id')->get()->map(static fn (object $r) => (array) $r)->all();
}

function avoucherRecipientOrder(string $recipient = 'ann@example.test', int $quantity = 2): array
{
    return [avoucherOrder([avoucherLine('GIFT-25', (string) $quantity)], '1001', 'live', ['email' => 'buyer@example.test', 'gift_recipient_email' => $recipient])];
}

function avoucherEraseRun(string $email): array
{
    $command = new RecipientEraseCommand();
    $command->setLaravel(Illuminate\Container\Container::getInstance());
    $tester = new CommandTester($command);

    return [$tester->execute(['email' => $email, '--force' => true, '--actor' => 'dpo', '--reason' => 'request']), $tester->getDisplay()];
}

it('sends through aFina and records the recipient and the buyer without a code, link or address', function () {
    avoucherShop($this->app, ...avoucherRecipientOrder());
    avoucherDeliver($this->app, avoucherCapture());

    $codes = array_column(app(Elcreator\aVoucher\Storefront\Storefront::class)->thankYou(['orderNumber' => '1001'])['cards'], 'code');
    $ids = DB::table('avoucher_gift_cards')->orderBy('code_id')->pluck('code_id')->all();
    DB::table('avoucher_recipients')->where('code_id', $ids[1])->delete();
    $this->app->make(ManagerActions::class)->resend('scommerce', '1001', 'manager:1');

    $rows = avoucherMailRows();
    expect(array_column($rows, 'kind'))->toBe(['giftcards', 'giftcards_resend', 'giftcards_resend'])
        ->and(array_column($rows, 'audience'))->toBe(['recipient', 'recipient', 'buyer'])
        ->and(array_column($rows, 'reference'))->toBe([(string) $ids[0], (string) $ids[0], (string) $ids[1]])
        ->and($rows[0]['package'])->toBe('aVoucher')
        ->and($rows[0]['outcome'])->toBe('sent')
        ->and($rows[0]['local_id'])->toBe('1001')
        ->and($this->cms->smtp->text())->toContain('ann@example.test')
        ->and($this->cms->events)->toBe([]);

    // The hash and the time are digits and hex, in which a code part could stand by chance.
    $stored = json_encode(array_map(static fn (array $r) => array_diff_key($r, ['address_hash' => 1, 'recorded_ts' => 1]), $rows)) . implode('', $this->log->lines);

    foreach ([...$codes, ...explode('-', $codes[0]), 'avoucher/codes', 'ann@example.test', 'buyer@example.test'] as $secret) {
        expect(stripos($stored, $secret))->toBeFalse("stored: {$secret}");
    }
})->skip($noPackageMails, 'aFina without PackageMails');

it('retries an e-mail whose answer got lost or that was refused for a while, and marks nothing', function (array $answers, string $outcome) {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')]));
    $this->cms->smtp = new AfinaFakeSmtp($answers);
    $event = avoucherCapture();

    $e = avoucherCaught(fn () => avoucherDeliver($this->app, $event));
    expect($e)->toBeInstanceOf(RetryableIntegrationException::class)
        ->and($e->getMessage())->toStartWith('MAIL_FAILED:')
        ->and(DB::table('avoucher_gift_cards')->whereNotNull('mailed_at')->count())->toBe(0);

    $this->cms->smtp = new AfinaFakeSmtp();
    expect(avoucherDeliver($this->app, $event)->receipt['mailed'])->toBe(1)
        ->and(array_column(avoucherMailRows(), 'outcome'))->toBe([$outcome, 'sent']);
})->with([
    'lost answer' => [['.' => ''], 'unconfirmed'],
    'refused for now' => [['RCPT' => "451 later\r\n"], 'failed'],
])->skip($noPackageMails, 'aFina without PackageMails');

it('logs no address when the mail system throws, and retries', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')]));
    $this->cms->throw = new RuntimeException('no route for buyer@example.test');

    expect(avoucherCaught(fn () => avoucherDeliver($this->app, avoucherCapture())))->toBeInstanceOf(RetryableIntegrationException::class)
        ->and($this->log->lines)->not->toBeEmpty()
        ->and(implode('', $this->log->lines))->not->toContain('buyer@example.test')
        ->and($this->cms->events)->toBe([])
        ->and(avoucherMailRows()[0]['outcome'])->toBe('unconfirmed');
})->skip($noPackageMails, 'aFina without PackageMails');

it('mails and erases without the log table', function () {
    Illuminate\Support\Facades\Schema::drop(PackageMails::TABLE);
    avoucherShop($this->app, ...avoucherRecipientOrder(quantity: 1));
    avoucherDeliver($this->app, avoucherCapture());

    expect(DB::table('avoucher_gift_cards')->whereNotNull('mailed_at')->count())->toBe(1)
        ->and(avoucherEraseRun('ann@example.test')[0])->toBe(0);
})->skip($noPackageMails, 'aFina without PackageMails');

it('still mails the other address when one is refused for good, and then fails as before', function () {
    // Valid to PHP, not taken by aFina: refused without retry.
    avoucherShop($this->app, ...avoucherRecipientOrder('"a@b"@example.test'));
    $event = avoucherCapture();

    expect(avoucherCaught(fn () => avoucherDeliver($this->app, $event)))->toBeInstanceOf(RetryableIntegrationException::class);
    $ids = DB::table('avoucher_gift_cards')->orderBy('code_id')->pluck('code_id')->all();
    DB::table('avoucher_recipients')->where('code_id', $ids[1])->delete();

    expect(avoucherCaught(fn () => avoucherDeliver($this->app, $event))->getMessage())->toStartWith('MAIL_FAILED:')
        ->and(DB::table('avoucher_gift_cards')->where('code_id', $ids[0])->value('mailed_at'))->toBeNull()
        ->and(DB::table('avoucher_gift_cards')->where('code_id', $ids[1])->value('mailed_at'))->not->toBeNull();
})->skip($noPackageMails, 'aFina without PackageMails');

it('issues and mails the later orders of an event when the address of an earlier one is refused for good', function () {
    avoucherShop($this->app, ...avoucherRecipientOrder('"a@b"@example.test', 1), ...[avoucherOrder([avoucherLine('GIFT-25')], '1002')]);
    $event = avoucherCapture();
    $payload = $event->payload;
    $payload['allocations'][] = ['order_local_id' => '1002'] + $payload['allocations'][0];
    $event = new Elcreator\aFina\Events\IntegrationEvent(...['payload' => $payload] + get_object_vars($event));

    expect(avoucherCaught(fn () => avoucherDeliver($this->app, $event)))->toBeInstanceOf(RetryableIntegrationException::class)
        ->and(DB::table('avoucher_gift_cards')->where('order_local_id', '1001')->value('mailed_at'))->toBeNull()
        ->and(DB::table('avoucher_gift_cards')->where('order_local_id', '1002')->value('mailed_at'))->not->toBeNull();
})->skip($noPackageMails, 'aFina without PackageMails');

it('leaves no address of a recipient who is erased while the e-mail goes out', function (array $answers, string $outcome, bool $mixed = false) {
    avoucherShop($this->app, ...avoucherRecipientOrder(...$mixed ? ['buyer@example.test', 2] : ['ann@example.test', 1]));

    if ($mixed) {
        // The first card is the buyer's own, the second names the buyer as its recipient.
        $this->cms->smtp = new AfinaFakeSmtp(['RCPT' => "451 later\r\n"]);
        avoucherCaught(fn () => avoucherDeliver($this->app, avoucherCapture()));
        DB::table('avoucher_recipients')->where('code_id', DB::table('avoucher_recipients')->min('code_id'))->delete();
        DB::table(PackageMails::TABLE)->delete();
    }

    $this->cms->smtp = new AfinaFakeSmtp($answers);
    $armed = true;
    // aFina looks at the marks after the sending and before it records.
    DB::connection()->listen(static function ($query) use (&$armed, $mixed) {
        if ($armed && str_contains($query->sql, 'afina_erasure_marks')) {
            $armed = false;
            expect(avoucherEraseRun($mixed ? 'buyer@example.test' : 'ann@example.test')[0])->toBe(0);
        }
    });

    try {
        avoucherDeliver($this->app, avoucherCapture());
    } catch (RetryableIntegrationException) {
    }

    expect($armed)->toBeFalse()->and(avoucherMailRows())->toHaveCount(1)
        ->and(avoucherMailRows()[0])->toMatchArray(['outcome' => $outcome, 'address_masked' => null, 'address_hash' => null]);
})->with(['sent' => [[], 'sent'], 'refused' => [['RCPT' => "451 later\r\n"], 'failed'], 'a card of the buyer first' => [[], 'sent', true]])->skip($noPackageMails, 'aFina without PackageMails');

it('keeps a mailer the site bound', function () {
    $own = new AvoucherFakeMailer();
    $this->app->instance(MailerInterface::class, $own);
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')]));
    avoucherDeliver($this->app, avoucherCapture());

    expect($own->sent)->toHaveCount(1)
        ->and(avoucherMailRows())->toBe([]);
})->skip($noPackageMails, 'aFina without PackageMails');

it('sends as before with an aFina that has no transport for packages', function () {
    $this->app = avoucherBoot();
    $this->app->instance(MailerInterface::class, new EvoMailer());
    expect(AfinaMails::find($this->app))->toBeNull();

    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')]));
    avoucherDeliver($this->app, avoucherCapture());

    expect(AvoucherTestCore::$mails)->toHaveCount(1)
        ->and(AvoucherTestCore::$mails[0]['logged'])->toBeFalse();
});

it('removes an erased recipient from the e-mail log with the command', function () {
    avoucherShop($this->app, ...avoucherRecipientOrder(quantity: 1));
    avoucherDeliver($this->app, avoucherCapture());
    expect(avoucherMailRows()[0]['address_masked'])->not->toBeNull();

    [$status, $output] = avoucherEraseRun('Ann@Example.test');

    expect($status)->toBe(0)
        ->and($output)->toContain('1 card(s)')->toContain('1 record(s)')
        ->and(avoucherMailRows()[0]['address_masked'])->toBeNull()
        ->and(avoucherMailRows()[0]['address_hash'])->toBeNull();
})->skip($noPackageMails, 'aFina without PackageMails');

it('does not report success while the address cannot be looked for, and finishes on a repeated run', function () {
    avoucherShop($this->app, ...avoucherRecipientOrder(quantity: 1));
    avoucherDeliver($this->app, avoucherCapture());
    $pepper = getenv(ErasurePepper::ENV);
    putenv(ErasurePepper::ENV . '=short');
    // As a new process: the log that sent keeps the pepper it read.
    $this->app->instance(PackageMails::class, new PackageMails(new SiteHtmlMail(fn () => $this->cms), $this->log));

    [$status, $output] = avoucherEraseRun('ann@example.test');

    expect($status)->toBe(1)
        ->and($output)->toContain('NOT removed')
        ->and(DB::table('avoucher_recipients')->count())->toBe(0)
        ->and(avoucherMailRows()[0]['address_masked'])->not->toBeNull();

    putenv(ErasurePepper::ENV . '=' . $pepper);
    $this->app->instance(PackageMails::class, new PackageMails(new SiteHtmlMail(fn () => $this->cms), $this->log));

    expect(avoucherEraseRun('ann@example.test')[0])->toBe(0)
        ->and(avoucherMailRows()[0]['address_masked'])->toBeNull();
})->skip($noPackageMails, 'aFina without PackageMails');

it('clears the log for every caller of evo.SubjectData', function (mixed $erasureId) {
    $this->app->make('config')->set('cms.settings.aFina.privacy.shared_subject', true);
    avoucherShop($this->app, ...avoucherRecipientOrder(quantity: 1));
    avoucherDeliver($this->app, avoucherCapture());
    $listener = new SubjectListener(fn () => $this->app->make(RecipientData::class), fn () => AfinaMails::find($this->app));

    $answer = $listener(['action' => 'erase', 'subject' => ['email' => 'ann@example.test'], 'dry_run' => false, 'actor' => 'dpo', 'reason' => 'request']
        + ($erasureId === null ? [] : ['erasure_id' => $erasureId]));

    expect($answer['erased'])->toBe(1)
        ->and(avoucherMailRows()[0]['address_masked'])->toBeNull();
})->with([
    'another caller' => [null],
    'aFina\'s erasure' => ['11111111-2222-3333-4444-555555555555'],
])->skip($noPackageMails, 'aFina without PackageMails');

it('finishes the log when an erasure is repeated that failed at its end', function () {
    $this->app->make('config')->set('cms.settings.aFina.privacy.shared_subject', true);
    avoucherShop($this->app, ...avoucherRecipientOrder(quantity: 1));
    avoucherDeliver($this->app, avoucherCapture());
    $calls = 0;
    $row = avoucherMailRows()[0];
    $listener = new SubjectListener(fn () => $this->app->make(RecipientData::class), function () use (&$calls, $row) {
        if (++$calls === 2) {
            // An e-mail went out meanwhile, and the log cannot be reached.
            DB::table(PackageMails::TABLE)->where('id', $row['id'])->update(['address_masked' => $row['address_masked'], 'address_hash' => $row['address_hash']]);

            throw new RuntimeException('gone');
        }

        return AfinaMails::find($this->app);
    });
    $erase = ['action' => 'erase', 'subject' => ['email' => 'ann@example.test'], 'dry_run' => false, 'actor' => 'dpo', 'reason' => 'request', 'erasure_id' => 'x'];

    expect(fn () => $listener($erase))->toThrow(RuntimeException::class)
        ->and(DB::table('avoucher_recipients')->count())->toBe(0)
        ->and(avoucherMailRows()[0]['address_masked'])->not->toBeNull();
    $listener(['dry_run' => true] + $erase);
    expect(avoucherMailRows()[0]['address_masked'])->not->toBeNull();
    $listener($erase);
    expect(avoucherMailRows()[0]['address_masked'])->toBeNull();
})->skip($noPackageMails, 'aFina without PackageMails');
