<?php

namespace App\Providers;

use App\Contracts\Receipts\ExternalReceiptClient;
use App\Contracts\Recovery\DurableOperationStore;
use App\Contracts\Recovery\RecoveryExecutionHook;
use App\Contracts\Sync\SyncExecutionHook;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchTransfer;
use App\Models\BusinessPeriod;
use App\Models\ConsignmentReceipt;
use App\Models\GoldItem;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Merchant;
use App\Models\MerchantPayment;
use App\Models\MerchantPurchase;
use App\Models\MerchantSettlement;
use App\Models\PosDevice;
use App\Models\ReceiptDelivery;
use App\Models\RecoveryDiscrepancy;
use App\Models\RecoveryRun;
use App\Models\ScrapGoldLot;
use App\Models\Shop;
use App\Models\SyncOperation;
use App\Models\Treasury;
use App\Models\User;
use App\Models\WastageRecord;
use App\Models\WorkshopOrder;
use App\Policies\AuditLogPolicy;
use App\Policies\BranchPolicy;
use App\Policies\BranchTransferPolicy;
use App\Policies\BusinessPeriodPolicy;
use App\Policies\ConsignmentReceiptPolicy;
use App\Policies\GoldItemPolicy;
use App\Policies\InvoicePolicy;
use App\Policies\JournalEntryPolicy;
use App\Policies\MerchantPaymentPolicy;
use App\Policies\MerchantPolicy;
use App\Policies\MerchantPurchasePolicy;
use App\Policies\MerchantSettlementPolicy;
use App\Policies\PosDevicePolicy;
use App\Policies\ReceiptDeliveryPolicy;
use App\Policies\RecoveryDiscrepancyPolicy;
use App\Policies\RecoveryRunPolicy;
use App\Policies\ScrapGoldLotPolicy;
use App\Policies\ShopPolicy;
use App\Policies\SyncOperationPolicy;
use App\Policies\TreasuryPolicy;
use App\Policies\UserPolicy;
use App\Policies\WastageRecordPolicy;
use App\Policies\WorkshopOrderPolicy;
use App\Services\Receipts\FakeExternalReceiptClient;
use App\Services\Receipts\HttpExternalReceiptClient;
use App\Services\Recovery\NullRecoveryExecutionHook;
use App\Services\Recovery\SqliteDurableOperationStore;
use App\Services\Sync\NullSyncExecutionHook;
use App\Services\Tenancy\OperatingContextResolver;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(OperatingContextResolver::class);

        $this->app->bind(ExternalReceiptClient::class, function (): ExternalReceiptClient {
            $driver = config('receipts.driver');

            if (! is_string($driver) || $driver === '') {
                throw new RuntimeException(
                    'External receipt driver is not configured. Explicitly set RECEIPT_DRIVER=http (required in production) or RECEIPT_DRIVER=fake (local/testing only).'
                );
            }

            if ($driver === 'fake') {
                if (! $this->app->environment(['local', 'testing'])) {
                    throw new RuntimeException(
                        sprintf(
                            "Receipt driver 'fake' is strictly prohibited in '%s' environment; configure RECEIPT_DRIVER=http.",
                            (string) $this->app->environment()
                        )
                    );
                }

                return new FakeExternalReceiptClient;
            }

            if ($driver === 'http') {
                $baseUrl = config('receipts.http.base_url');
                $isValidUrl = is_string($baseUrl)
                    && $baseUrl !== ''
                    && filter_var($baseUrl, FILTER_VALIDATE_URL) !== false
                    && in_array(strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME)), ['http', 'https'], true);

                if ($this->app->environment('production') && ! $isValidUrl) {
                    throw new RuntimeException(
                        'External receipt HTTP driver requires a valid RECEIPT_HTTP_BASE_URL (http:// or https://) in production.'
                    );
                }

                return new HttpExternalReceiptClient;
            }

            throw new InvalidArgumentException(
                "Invalid receipt driver '{$driver}'. Supported values are strictly case-sensitive: 'http' (or 'fake' in local/testing only)."
            );
        });

        $this->app->bind(SyncExecutionHook::class, NullSyncExecutionHook::class);

        $this->app->bind(DurableOperationStore::class, static fn (): DurableOperationStore => new SqliteDurableOperationStore);
        $this->app->bind(RecoveryExecutionHook::class, NullRecoveryExecutionHook::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Shop::class, ShopPolicy::class);
        Gate::policy(Branch::class, BranchPolicy::class);
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(AuditLog::class, AuditLogPolicy::class);
        Gate::policy(ScrapGoldLot::class, ScrapGoldLotPolicy::class);
        Gate::policy(GoldItem::class, GoldItemPolicy::class);
        Gate::policy(WorkshopOrder::class, WorkshopOrderPolicy::class);
        Gate::policy(WastageRecord::class, WastageRecordPolicy::class);
        Gate::policy(BranchTransfer::class, BranchTransferPolicy::class);
        Gate::policy(ConsignmentReceipt::class, ConsignmentReceiptPolicy::class);
        Gate::policy(Invoice::class, InvoicePolicy::class);
        Gate::policy(Treasury::class, TreasuryPolicy::class);
        Gate::policy(Merchant::class, MerchantPolicy::class);
        Gate::policy(BusinessPeriod::class, BusinessPeriodPolicy::class);
        Gate::policy(JournalEntry::class, JournalEntryPolicy::class);
        Gate::policy(MerchantPurchase::class, MerchantPurchasePolicy::class);
        Gate::policy(MerchantSettlement::class, MerchantSettlementPolicy::class);
        Gate::policy(MerchantPayment::class, MerchantPaymentPolicy::class);
        Gate::policy(PosDevice::class, PosDevicePolicy::class);
        Gate::policy(SyncOperation::class, SyncOperationPolicy::class);
        Gate::policy(ReceiptDelivery::class, ReceiptDeliveryPolicy::class);
        Gate::policy(RecoveryRun::class, RecoveryRunPolicy::class);
        Gate::policy(RecoveryDiscrepancy::class, RecoveryDiscrepancyPolicy::class);

        ResetPassword::createUrlUsing(function (User $user, string $token): string {
            return rtrim((string) config('app.url'), '/').'/reset-password?token='.$token.'&email='.urlencode($user->email);
        });

        RateLimiter::for('auth-login', function (Request $request) {
            $email = strtolower((string) $request->input('email', ''));

            return [
                Limit::perMinute(10)->by($request->ip().'|'.$email),
            ];
        });

        RateLimiter::for('auth-password', function (Request $request) {
            $email = strtolower((string) $request->input('email', ''));

            return [
                Limit::perMinute(5)->by($request->ip().'|'.$email),
            ];
        });

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(120)->by((string) ($request->user()?->id ?? $request->ip()));
        });
    }
}
