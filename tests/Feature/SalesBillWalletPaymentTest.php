<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\SalesBillController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SalesBillWalletPaymentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        Schema::create('sales_bills', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->decimal('total_amount', 10, 2);
            $table->decimal('points_discount_amount', 10, 2)->default(0);
            $table->decimal('paid_amount', 10, 2)->default(0);
            $table->decimal('due_amount', 10, 2)->default(0);
            $table->decimal('cash_received', 10, 2)->default(0);
            $table->decimal('online_received', 10, 2)->default(0);
            $table->decimal('wallet_received', 10, 2)->default(0);
            $table->decimal('balance_return', 10, 2)->default(0);
            $table->string('payment_status')->nullable();
            $table->string('bill_status')->nullable();
            $table->string('last_idempotency_key_payment')->nullable();
            $table->timestamps();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->decimal('opening_balance', 12, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('sales_bill_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sales_bill_id');
            $table->string('method');
            $table->decimal('amount', 10, 2);
            $table->string('transaction_id')->nullable();
            $table->string('gateway')->nullable();
            $table->string('status')->default('success');
            $table->timestamps();
        });

        Schema::create('customer_wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id');
            $table->string('type');
            $table->decimal('amount', 12, 2);
            $table->decimal('balance_before', 12, 2);
            $table->decimal('balance_after', 12, 2);
            $table->string('source_type');
            $table->unsignedBigInteger('source_id')->nullable();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        $migration = require database_path('migrations/2026_11_30_000000_create_sales_bill_wallet_payment_requests_table.php');
        $migration->up();

        DB::table('customers')->insert([
            'id' => 1,
            'opening_balance' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('sales_bills')->insert([
            'id' => 1,
            'store_id' => 1,
            'customer_id' => 1,
            'total_amount' => 72,
            'points_discount_amount' => 0,
            'paid_amount' => 0,
            'due_amount' => 72,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = new User;
        $user->forceFill(['id' => 1, 'store_id' => 1, 'role' => 'admin']);
        Auth::setUser($user);
    }

    public function test_replayed_wallet_payment_does_not_debit_the_wallet_again(): void
    {
        $this->payWithWallet('request-a', 36);
        $this->payWithWallet('request-b', 18);

        $response = $this->payWithWallet('request-a', 36);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(46.0, (float) DB::table('customers')->value('opening_balance'));
        $this->assertSame(2, DB::table('customer_wallet_transactions')->count());
    }

    public function test_wallet_payment_cannot_exceed_the_bill_remaining_due(): void
    {
        $this->payWithWallet('request-a', 36);
        $this->payWithWallet('request-b', 18);

        $response = $this->payWithWallet('request-c', 19);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(46.0, (float) DB::table('customers')->value('opening_balance'));
        $this->assertSame(2, DB::table('customer_wallet_transactions')->count());
    }

    private function payWithWallet(string $idempotencyKey, float $amount)
    {
        $request = Request::create(
            '/api/sales-bills/pay',
            'POST',
            [
                'sales_bill_id' => 1,
                'payments' => [
                    ['method' => 'wallet', 'amount' => $amount],
                ],
            ],
            [],
            [],
            ['HTTP_IDEMPOTENCY_KEY' => $idempotencyKey]
        );
        $request->setUserResolver(fn () => Auth::user());

        return app(SalesBillController::class)->pay($request);
    }
}
