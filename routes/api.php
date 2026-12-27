<?php

use Crater\Http\Controllers\AppVersionController;
use Crater\Http\Controllers\V1\Admin\Auth\ForgotPasswordController;
use Crater\Http\Controllers\V1\Admin\Auth\ResetPasswordController;
use Crater\Http\Controllers\V1\Admin\Accounting\AccountsController as AccountingAccountsController;
use Crater\Http\Controllers\V1\Admin\Accounting\JournalEntriesController;
use Crater\Http\Controllers\V1\Admin\Accounting\BankAccountsController;
use Crater\Http\Controllers\V1\Admin\Accounting\BankTransactionsController;
use Crater\Http\Controllers\V1\Admin\Accounting\PlaidController;
use Crater\Http\Controllers\V1\Admin\Accounting\RulesController as AccountingRulesController;
use Crater\Http\Controllers\V1\Admin\Accounting\TransactionCategoriesController;
use Crater\Http\Controllers\V1\Admin\Accounting\ReportsController as AccountingReportsController;
use Crater\Http\Controllers\V1\Admin\Accounting\ApAgingController;
use Crater\Http\Controllers\V1\Admin\Purchases\BillPaymentsController;
use Crater\Http\Controllers\V1\Admin\Purchases\BillsController;
use Crater\Http\Controllers\V1\Admin\Purchases\PurchaseNextNumberController;
use Crater\Http\Controllers\V1\Admin\Purchases\VendorEstimatesController;
use Crater\Http\Controllers\V1\Admin\Purchases\VendorsController;
use Crater\Http\Controllers\V1\Admin\Backup\BackupsController;
use Crater\Http\Controllers\V1\Admin\Backup\DownloadBackupController;
use Crater\Http\Controllers\V1\Admin\Company\CompaniesController;
use Crater\Http\Controllers\V1\Admin\Company\CompanyController as AdminCompanyController;
use Crater\Http\Controllers\V1\Admin\Customer\CustomersController;
use Crater\Http\Controllers\V1\Admin\Customer\CustomerStatsController;
use Crater\Http\Controllers\V1\Admin\CustomField\CustomFieldsController;
use Crater\Http\Controllers\V1\Admin\Dashboard\DashboardController;
use Crater\Http\Controllers\V1\Admin\Estimate\ChangeEstimateStatusController;
use Crater\Http\Controllers\V1\Admin\Estimate\ConvertEstimateController;
use Crater\Http\Controllers\V1\Admin\Estimate\EstimatesController;
use Crater\Http\Controllers\V1\Admin\Estimate\EstimateTemplatesController;
use Crater\Http\Controllers\V1\Admin\Estimate\SendEstimateController;
use Crater\Http\Controllers\V1\Admin\Estimate\SendEstimatePreviewController;
use Crater\Http\Controllers\V1\Admin\ExchangeRate\ExchangeRateProviderController;
use Crater\Http\Controllers\V1\Admin\ExchangeRate\GetActiveProviderController;
use Crater\Http\Controllers\V1\Admin\ExchangeRate\GetExchangeRateController;
use Crater\Http\Controllers\V1\Admin\ExchangeRate\GetSupportedCurrenciesController;
use Crater\Http\Controllers\V1\Admin\ExchangeRate\GetUsedCurrenciesController;
use Crater\Http\Controllers\V1\Admin\Expense\ExpenseCategoriesController;
use Crater\Http\Controllers\V1\Admin\Expense\ExpensesController;
use Crater\Http\Controllers\V1\Admin\Expense\ShowReceiptController;
use Crater\Http\Controllers\V1\Admin\Expense\UploadReceiptController;
use Crater\Http\Controllers\V1\Admin\General\BootstrapController;
use Crater\Http\Controllers\V1\Admin\General\BulkExchangeRateController;
use Crater\Http\Controllers\V1\Admin\General\ConfigController;
use Crater\Http\Controllers\V1\Admin\General\CountriesController;
use Crater\Http\Controllers\V1\Admin\General\CurrenciesController;
use Crater\Http\Controllers\V1\Admin\General\DateFormatsController;
use Crater\Http\Controllers\V1\Admin\General\GetAllUsedCurrenciesController;
use Crater\Http\Controllers\V1\Admin\General\NextNumberController;
use Crater\Http\Controllers\V1\Admin\General\NotesController;
use Crater\Http\Controllers\V1\Admin\General\NumberPlaceholdersController;
use Crater\Http\Controllers\V1\Admin\General\SearchController;
use Crater\Http\Controllers\V1\Admin\General\SearchUsersController;
use Crater\Http\Controllers\V1\Admin\General\TimezonesController;
use Crater\Http\Controllers\V1\Admin\Invoice\ChangeInvoiceStatusController;
use Crater\Http\Controllers\V1\Admin\Invoice\CloneInvoiceController;
use Crater\Http\Controllers\V1\Admin\Invoice\InvoicesController;
use Crater\Http\Controllers\V1\Admin\Invoice\InvoiceTemplatesController;
use Crater\Http\Controllers\V1\Admin\Invoice\SendInvoiceController;
use Crater\Http\Controllers\V1\Admin\Invoice\SendInvoicePreviewController;
use Crater\Http\Controllers\V1\Admin\Item\ItemsController;
use Crater\Http\Controllers\V1\Admin\Item\UnitsController;
use Crater\Http\Controllers\V1\Admin\Mobile\AccountController;
use Crater\Http\Controllers\V1\Admin\Mobile\AppVersionPolicyController;
use Crater\Http\Controllers\V1\Admin\Mobile\AuthController;
use Crater\Http\Controllers\V1\Admin\Mobile\DeviceController;
use Crater\Http\Controllers\V1\Admin\Mobile\UploadsController;
use Crater\Http\Controllers\V1\Admin\Modules\ApiTokenController;
use Crater\Http\Controllers\V1\Admin\Modules\CheckoutModuleController;
use Crater\Http\Controllers\V1\Admin\Modules\CompleteModuleInstallationController;
use Crater\Http\Controllers\V1\Admin\Modules\ConnectModuleController;
use Crater\Http\Controllers\V1\Admin\Modules\CopyModuleController;
use Crater\Http\Controllers\V1\Admin\Modules\DisableModuleController;
use Crater\Http\Controllers\V1\Admin\Modules\DisconnectModuleController;
use Crater\Http\Controllers\V1\Admin\Modules\DownloadModuleController;
use Crater\Http\Controllers\V1\Admin\Modules\EnableModuleController;
use Crater\Http\Controllers\V1\Admin\Modules\ModuleController;
use Crater\Http\Controllers\V1\Admin\Modules\ModulesController;
use Crater\Http\Controllers\V1\Admin\Modules\RefreshModulesController;
use Crater\Http\Controllers\V1\Admin\Modules\UnzipModuleController;
use Crater\Http\Controllers\V1\Admin\Modules\UploadModuleController;
use Crater\Http\Controllers\V1\Admin\Payment\PaymentMethodsController;
use Crater\Http\Controllers\V1\Admin\Payment\PaymentsController;
use Crater\Http\Controllers\V1\Admin\Payment\SendPaymentController;
use Crater\Http\Controllers\V1\Admin\Payment\SendPaymentPreviewController;
use Crater\Http\Controllers\V1\Admin\RecurringInvoice\RecurringInvoiceController;
use Crater\Http\Controllers\V1\Admin\RecurringInvoice\RecurringInvoiceFrequencyController;
use Crater\Http\Controllers\V1\Admin\Role\AbilitiesController;
use Crater\Http\Controllers\V1\Admin\Role\RolesController;
use Crater\Http\Controllers\V1\Admin\Settings\CompanyController;
use Crater\Http\Controllers\V1\Admin\Settings\CompanyCurrencyCheckTransactionsController;
use Crater\Http\Controllers\V1\Admin\Settings\DiskController;
use Crater\Http\Controllers\V1\Admin\Settings\GetCompanyMailConfigurationController;
use Crater\Http\Controllers\V1\Admin\Settings\GetCompanySettingsController;
use Crater\Http\Controllers\V1\Admin\Settings\GetSettingsController;
use Crater\Http\Controllers\V1\Admin\Settings\GetUserSettingsController;
use Crater\Http\Controllers\V1\Admin\Settings\MailConfigurationController;
use Crater\Http\Controllers\V1\Admin\Settings\TaxTypesController;
use Crater\Http\Controllers\V1\Admin\Settings\UpdateCompanySettingsController;
use Crater\Http\Controllers\V1\Admin\Settings\UpdateSettingsController;
use Crater\Http\Controllers\V1\Admin\Settings\UpdateUserSettingsController;
use Crater\Http\Controllers\V1\Admin\Update\CheckVersionController;
use Crater\Http\Controllers\V1\Admin\Update\CopyFilesController;
use Crater\Http\Controllers\V1\Admin\Update\DeleteFilesController;
use Crater\Http\Controllers\V1\Admin\Update\DownloadUpdateController;
use Crater\Http\Controllers\V1\Admin\Update\FinishUpdateController;
use Crater\Http\Controllers\V1\Admin\Update\MigrateUpdateController;
use Crater\Http\Controllers\V1\Admin\Update\UnzipUpdateController;
use Crater\Http\Controllers\V1\Admin\Users\UsersController;
use Crater\Http\Controllers\V1\Customer\Auth\ForgotPasswordController as AuthForgotPasswordController;
use Crater\Http\Controllers\V1\Customer\Auth\ResetPasswordController as AuthResetPasswordController;
use Crater\Http\Controllers\V1\Customer\Estimate\AcceptEstimateController as CustomerAcceptEstimateController;
use Crater\Http\Controllers\V1\Customer\Estimate\EstimatesController as CustomerEstimatesController;
use Crater\Http\Controllers\V1\Customer\Expense\ExpensesController as CustomerExpensesController;
use Crater\Http\Controllers\V1\Customer\General\BootstrapController as CustomerBootstrapController;
use Crater\Http\Controllers\V1\Customer\General\DashboardController as CustomerDashboardController;
use Crater\Http\Controllers\V1\Customer\General\ProfileController as CustomerProfileController;
use Crater\Http\Controllers\V1\Customer\Invoice\InvoicesController as CustomerInvoicesController;
use Crater\Http\Controllers\V1\Customer\Payment\PaymentMethodController;
use Crater\Http\Controllers\V1\Customer\Payment\PaymentsController as CustomerPaymentsController;
use Crater\Http\Controllers\V1\Installation\AppDomainController;
use Crater\Http\Controllers\V1\Installation\DatabaseConfigurationController;
use Crater\Http\Controllers\V1\Installation\FilePermissionsController;
use Crater\Http\Controllers\V1\Installation\FinishController;
use Crater\Http\Controllers\V1\Installation\LoginController;
use Crater\Http\Controllers\V1\Installation\OnboardingWizardController;
use Crater\Http\Controllers\V1\Installation\RequirementsController;
use Crater\Http\Controllers\V1\Webhook\CronJobController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/


// ping
//----------------------------------

Route::get('ping', function () {
    return response()->json([
        'success' => 'crater-self-hosted',
    ]);
})->name('ping');


// Version 1 endpoints
// --------------------------------------
Route::prefix('/v1')->group(function () {


    // App version
    // ----------------------------------

    Route::get('/app/version', AppVersionController::class);

    // Mobile: version policy (public, asked before sign-in) and the signed PUT target used when uploads run on a non-S3 disk (dev/tests)
    Route::get('/app/version-policy', AppVersionPolicyController::class)->middleware('throttle:60,1,version-policy');

    Route::put('/uploads/local/{upload}', [UploadsController::class, 'putLocal'])
        ->middleware([\Illuminate\Routing\Middleware\ValidateSignature::class, 'throttle:60,1,uploads-local'])->name('uploads.local');


    // Authentication & Password Reset
    //----------------------------------

    Route::group(['prefix' => 'auth'], function () {
        Route::post('login', [AuthController::class, 'login']);

        Route::post('logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');

        // Send reset password mail
        Route::post('password/email', [ForgotPasswordController::class, 'sendResetLinkEmail'])->middleware("throttle:10,2");

        // handle reset password form process
        Route::post('reset/password', [ResetPasswordController::class, 'reset']);
    });


    // Countries
    //----------------------------------

    Route::get('/countries', CountriesController::class);


    // Onboarding
    //----------------------------------

    Route::middleware(['redirect-if-installed'])->prefix('installation')->group(function () {
        Route::get('/wizard-step', [OnboardingWizardController::class, 'getStep']);

        Route::post('/wizard-step', [OnboardingWizardController::class, 'updateStep']);

        Route::get('/requirements', [RequirementsController::class, 'requirements']);

        Route::get('/permissions', [FilePermissionsController::class, 'permissions']);

        Route::post('/database/config', [DatabaseConfigurationController::class, 'saveDatabaseEnvironment']);

        Route::get('/database/config', [DatabaseConfigurationController::class, 'getDatabaseEnvironment']);

        Route::put('/set-domain', AppDomainController::class);

        Route::post('/login', LoginController::class);

        Route::post('/finish', FinishController::class);
    });


    // Marketplace -> platform webhooks (signed with the install secret; see MarketplaceWebhookController)
    Route::post('/marketplace/webhook', \Crater\Http\Controllers\V1\Admin\Modules\MarketplaceWebhookController::class)->middleware('throttle:60,1');

    // Plaid bank-feed webhook: public, acknowledged only with a valid Plaid-Verification JWT (401 otherwise)
    Route::post('/accounting/plaid/webhook', [PlaidController::class, 'webhook'])->middleware('throttle:60,1');

    // Payment links: signed public pay page + provider webhook (tenant = owner of the link / webhook key)
    require base_path('Modules/PaymentLinks/routes_public.php');

    Route::middleware(['auth:sanctum', 'mfa', 'company', 'tenant', 'idempotent'])->group(function () {
        Route::middleware(['bouncer', 'read-only-role'])->group(function () {

            // Bootstrap
            //----------------------------------

            Route::get('/bootstrap', BootstrapController::class);

            // Currencies
            //----------------------------------

            Route::prefix('/currencies')->group(function () {
                Route::get('/used', GetAllUsedCurrenciesController::class);

                Route::post('/bulk-update-exchange-rate', BulkExchangeRateController::class);
            });


            // Dashboard
            //----------------------------------

            Route::get('/dashboard', DashboardController::class);


            // Auth check
            //----------------------------------

            Route::get('/auth/check', [AuthController::class, 'check']);


            // Search users
            //----------------------------------

            Route::get('/search', SearchController::class);

            Route::get('/search/user', SearchUsersController::class);


            // MISC
            //----------------------------------

            Route::get('/config', ConfigController::class);

            Route::get('/currencies', CurrenciesController::class);

            Route::get('/timezones', TimezonesController::class);

            Route::get('/date/formats', DateFormatsController::class);

            Route::get('/next-number', NextNumberController::class);

            Route::get('/number-placeholders', NumberPlaceholdersController::class);

            Route::get('/current-company', AdminCompanyController::class);


            // Customers
            //----------------------------------

            Route::post('/customers/delete', [CustomersController::class, 'delete']);

            Route::get('customers/{customer}/stats', CustomerStatsController::class);

            Route::resource('customers', CustomersController::class)->except(['create', 'edit', 'destroy']); // delete = POST customers/delete


            // Items
            //----------------------------------

            Route::post('/items/delete', [ItemsController::class, 'delete']);

            Route::resource('items', ItemsController::class)->except(['create', 'edit', 'destroy']); // delete = POST items/delete

            Route::resource('units', UnitsController::class)->except(['create', 'edit']);


            // Invoices
            //-------------------------------------------------

            Route::get('/invoices/{invoice}/send/preview', SendInvoicePreviewController::class);

            Route::post('/invoices/{invoice}/send', SendInvoiceController::class);

            Route::post('/invoices/{invoice}/clone', CloneInvoiceController::class);

            Route::post('/invoices/{invoice}/status', ChangeInvoiceStatusController::class);

            Route::post('/invoices/delete', [InvoicesController::class, 'delete']);

            Route::get('/invoices/templates', InvoiceTemplatesController::class);

            Route::apiResource('invoices', InvoicesController::class)->except(['destroy']); // delete = POST invoices/delete


            // Recurring Invoice
            //-------------------------------------------------

            Route::get('/recurring-invoice-frequency', RecurringInvoiceFrequencyController::class);

            Route::post('/recurring-invoices/delete', [RecurringInvoiceController::class, 'delete']);

            Route::apiResource('recurring-invoices', RecurringInvoiceController::class)->except(['destroy']); // delete = POST recurring-invoices/delete


            // Estimates
            //-------------------------------------------------

            Route::get('/estimates/{estimate}/send/preview', SendEstimatePreviewController::class);

            Route::post('/estimates/{estimate}/send', SendEstimateController::class);

            Route::post('/estimates/{estimate}/status', ChangeEstimateStatusController::class);

            Route::post('/estimates/{estimate}/convert-to-invoice', ConvertEstimateController::class);

            Route::get('/estimates/templates', EstimateTemplatesController::class);

            Route::post('/estimates/delete', [EstimatesController::class, 'delete']);

            Route::apiResource('estimates', EstimatesController::class)->except(['destroy']); // delete = POST estimates/delete


            // Expenses
            //----------------------------------

            Route::get('/expenses/{expense}/show/receipt', ShowReceiptController::class);

            Route::post('/expenses/{expense}/upload/receipts', UploadReceiptController::class);

            Route::post('/expenses/delete', [ExpensesController::class, 'delete']);

            Route::apiResource('expenses', ExpensesController::class)->except(['destroy']); // delete = POST expenses/delete

            // Presigned receipt upload for files above the 64 KB body limit (client PUTs to R2, then confirms)
            Route::post('/uploads/presign', [UploadsController::class, 'presign'])->middleware('throttle:30,1,uploads-presign');
            Route::post('/uploads/confirm', [UploadsController::class, 'confirm'])->middleware('throttle:60,1,uploads-confirm');

            Route::apiResource('categories', ExpenseCategoriesController::class);


            // Payments
            //----------------------------------

            Route::get('/payments/{payment}/send/preview', SendPaymentPreviewController::class);

            Route::post('/payments/{payment}/send', SendPaymentController::class);

            Route::post('/payments/delete', [PaymentsController::class, 'delete']);

            Route::apiResource('payments', PaymentsController::class)->except(['destroy']); // delete = POST payments/delete

            Route::apiResource('payment-methods', PaymentMethodsController::class);


            // Custom fields
            //----------------------------------

            Route::resource('custom-fields', CustomFieldsController::class)->except(['create', 'edit']);


            // Accounting (embedded general ledger)
            //----------------------------------

            Route::prefix('/accounting')->middleware('module:accounting')->group(function () {
                Route::get('/accounts/tree', [AccountingAccountsController::class, 'tree']);

                Route::apiResource('accounts', AccountingAccountsController::class);

                Route::post('/journal-entries/{journal_entry}/void', [JournalEntriesController::class, 'void']);

                Route::post('/journal-entries/{journal_entry}/reverse', [JournalEntriesController::class, 'reverse']);

                Route::apiResource('journal-entries', JournalEntriesController::class)->only(['index', 'show', 'store']);

                Route::get('/reports/ap-aging', ApAgingController::class)->middleware('module:purchases');

                // Sales credit/debit notes (GSTR-1 CDNR ready), advances/refunds, expense GST split
                Route::get('/sales-notes/next-number', [\Crater\Http\Controllers\V1\Admin\Accounting\SalesNotesController::class, 'nextNumber']);
                Route::get('/sales-notes/cdnr', [\Crater\Http\Controllers\V1\Admin\Accounting\SalesNotesController::class, 'cdnr']);
                Route::get('/sales-notes/{sales_note}/pdf', [\Crater\Http\Controllers\V1\Admin\Accounting\SalesNotesController::class, 'pdf']);
                Route::apiResource('sales-notes', \Crater\Http\Controllers\V1\Admin\Accounting\SalesNotesController::class);

                Route::get('/credit-settlements/open', [\Crater\Http\Controllers\V1\Admin\Accounting\CreditSettlementsController::class, 'open']);
                Route::get('/credit-settlements/reconciliation', [\Crater\Http\Controllers\V1\Admin\Accounting\CreditSettlementsController::class, 'reconciliation']);
                Route::apiResource('credit-settlements', \Crater\Http\Controllers\V1\Admin\Accounting\CreditSettlementsController::class)->only(['index', 'store', 'destroy']);

                Route::get('/expenses/{expense}/gst', [\Crater\Http\Controllers\V1\Admin\Accounting\ExpenseGstController::class, 'show']);
                Route::put('/expenses/{expense}/gst', [\Crater\Http\Controllers\V1\Admin\Accounting\ExpenseGstController::class, 'update']);

                Route::get('/reports/{report}', [AccountingReportsController::class, 'show'])
                    ->where('report', 'trial-balance|balance-sheet|income-statement|cash-flow|general-ledger|ar-aging');

                Route::middleware('module:banking')->group(function () {
                    // Banking: accounts, statement import, transactions, categorisation, rules, Plaid
                    Route::get('/bank-accounts/summary', [BankAccountsController::class, 'summary']);
                    Route::post('/bank-accounts/{bank_account}/import/preview', [BankAccountsController::class, 'importPreview']);
                    Route::post('/bank-accounts/{bank_account}/import', [BankAccountsController::class, 'import']);
                    Route::get('/bank-accounts/{bank_account}/reconciliation', [BankAccountsController::class, 'reconciliation']);
                    Route::apiResource('bank-accounts', BankAccountsController::class);

                    Route::post('/bank-transactions/auto-categorize', [BankTransactionsController::class, 'autoCategorize']);
                    Route::post('/bank-transactions/{bank_transaction}/categorize', [BankTransactionsController::class, 'categorize']);
                    Route::post('/bank-transactions/{bank_transaction}/match', [BankTransactionsController::class, 'match']);
                    Route::post('/bank-transactions/{bank_transaction}/ignore', [BankTransactionsController::class, 'ignore']);
                    Route::post('/bank-transactions/{bank_transaction}/undo', [BankTransactionsController::class, 'undo']);
                    Route::apiResource('bank-transactions', BankTransactionsController::class)->only(['index', 'show']);

                    Route::apiResource('rules', AccountingRulesController::class);
                    Route::apiResource('transaction-categories', TransactionCategoriesController::class)->only(['index', 'store', 'update', 'destroy']);

                    Route::post('/plaid/link-token', [PlaidController::class, 'linkToken']);
                    Route::post('/plaid/exchange', [PlaidController::class, 'exchange']);
                    Route::post('/plaid/sync', [PlaidController::class, 'sync']);
                });
            });


            // Audit log (owner only, read-only)
            //----------------------------------

            Route::prefix('/audit-logs')->middleware('module:audit-log')->group(function () {
                Route::get('/verify', [\Crater\Http\Controllers\V1\Admin\Audit\AuditLogsController::class, 'verify']);

                Route::get('/export', [\Crater\Http\Controllers\V1\Admin\Audit\AuditLogsController::class, 'export']);

                Route::get('/for/{type}/{id}', [\Crater\Http\Controllers\V1\Admin\Audit\AuditLogsController::class, 'forModel']);

                Route::get('/{id}', [\Crater\Http\Controllers\V1\Admin\Audit\AuditLogsController::class, 'show'])->whereNumber('id');

                Route::get('/', [\Crater\Http\Controllers\V1\Admin\Audit\AuditLogsController::class, 'index']);
            });


            // India compliance: GST data model helpers, GSTR-1 / GSTR-3B, Tally export, TDS/TCS masters
            //----------------------------------

            Route::prefix('/gst')->group(function () {
                Route::get('/states', [\Crater\Http\Controllers\V1\Admin\Gst\GstController::class, 'states']);
                Route::get('/validate-gstin', [\Crater\Http\Controllers\V1\Admin\Gst\GstController::class, 'validateGstin']);
                Route::post('/tax-suggestion', [\Crater\Http\Controllers\V1\Admin\Gst\GstController::class, 'suggest']);
                Route::get('/reports/{report}', [\Crater\Http\Controllers\V1\Admin\Gst\GstReportsController::class, 'show'])->where('report', 'gstr1|gstr3b');
            });

            // GST compliance module (GSP: e-invoice, e-way bill, GSTR-2B/IMS, GSTR JSON export, TDS 26Q) - licensed, owner only
            Route::prefix('/gst-compliance')->middleware('module:gst-compliance')->group(base_path('Modules/GstCompliance/Routes/api.php'));

            Route::get('/tally/export', \Crater\Http\Controllers\V1\Admin\Gst\TallyExportController::class);

            // Enterprise modules (routes live next to their code; each gated by ->middleware('module:<slug>'))
            require base_path('Modules/TallyImport/routes.php');
            require base_path('Modules/PaymentLinks/routes.php');
            require base_path('Modules/Approvals/routes.php');

            Route::prefix('/tax')->group(function () {
                Route::post('/sections/seed', [\Crater\Http\Controllers\V1\Admin\Tax\DeductionSectionsController::class, 'seed']);
                Route::post('/sections/{kind}/calculate', [\Crater\Http\Controllers\V1\Admin\Tax\DeductionSectionsController::class, 'calculate'])->where('kind', 'tds|tcs');
                Route::get('/sections/{kind}', [\Crater\Http\Controllers\V1\Admin\Tax\DeductionSectionsController::class, 'index'])->where('kind', 'tds|tcs');
                Route::put('/sections/{kind}/{id}', [\Crater\Http\Controllers\V1\Admin\Tax\DeductionSectionsController::class, 'update'])->where('kind', 'tds|tcs')->whereNumber('id');
            });


            // Purchases & payables (vendors, bills, vendor payments, received estimates)
            //----------------------------------

            Route::prefix('/purchases')->middleware('module:purchases')->group(function () {
                Route::get('/next-number', PurchaseNextNumberController::class);

                Route::get('/vendors/{vendor}/stats', [VendorsController::class, 'stats']);

                Route::apiResource('vendors', VendorsController::class);

                Route::post('/bills/{bill}/receive', [BillsController::class, 'receive']);

                Route::post('/bills/{bill}/clone', [BillsController::class, 'clone']);

                Route::post('/bills/{bill}/attachments', [BillsController::class, 'addAttachment']);

                Route::delete('/bills/{bill}/attachments/{media}', [BillsController::class, 'removeAttachment']);

                Route::apiResource('bills', BillsController::class);

                Route::apiResource('bill-payments', BillPaymentsController::class);

                Route::post('/vendor-estimates/{vendor_estimate}/convert', [VendorEstimatesController::class, 'convert']);

                Route::apiResource('vendor-estimates', VendorEstimatesController::class);
            });


            // Inventory + AI assistant modules (routes live next to the module code; licence-gated by `module:<slug>`)
            //----------------------------------

            Route::prefix('/inventory')->middleware('module:inventory')->group(base_path('Modules/Inventory/Routes/api.php'));

            Route::prefix('/ai')->middleware('module:ai-assistant')->group(base_path('Modules/AiAssistant/Routes/api.php'));


            // Backup & Disk
            //----------------------------------

            Route::apiResource('backups', BackupsController::class)->except(['show', 'update']);

            Route::apiResource('/disks', DiskController::class);

            Route::get('download-backup', DownloadBackupController::class);

            Route::get('/disk/drivers', [DiskController::class, 'getDiskDrivers']);


            // Exchange Rate
            //----------------------------------

            Route::get('/currencies/{currency}/exchange-rate', GetExchangeRateController::class);

            Route::get('/currencies/{currency}/active-provider', GetActiveProviderController::class);

            Route::get('/used-currencies', GetUsedCurrenciesController::class);

            Route::get('/supported-currencies', GetSupportedCurrenciesController::class);

            Route::apiResource('exchange-rate-providers', ExchangeRateProviderController::class);


            // Settings
            //----------------------------------


            Route::get('/me', [CompanyController::class, 'getUser']);

            Route::put('/me', [CompanyController::class, 'updateProfile']);

            Route::get('/me/settings', GetUserSettingsController::class);

            Route::put('/me/settings', UpdateUserSettingsController::class);

            Route::post('/me/upload-avatar', [CompanyController::class, 'uploadAvatar']);


            Route::put('/company', [CompanyController::class, 'updateCompany']);

            Route::post('/company/upload-logo', [CompanyController::class, 'uploadCompanyLogo']);

            Route::get('/company/settings', GetCompanySettingsController::class);

            Route::post('/company/settings', UpdateCompanySettingsController::class);

            Route::get('/settings', GetSettingsController::class);

            Route::post('/settings', UpdateSettingsController::class);

            Route::get('/company/has-transactions', CompanyCurrencyCheckTransactionsController::class);


            // Mails
            //----------------------------------

            Route::get('/mail/drivers', [MailConfigurationController::class, 'getMailDrivers']);

            Route::get('/mail/config', [MailConfigurationController::class, 'getMailEnvironment']);

            Route::post('/mail/config', [MailConfigurationController::class, 'saveMailEnvironment']);

            Route::post('/mail/test', [MailConfigurationController::class, 'testEmailConfig']);

            Route::get('/company/mail/config', GetCompanyMailConfigurationController::class);

            Route::apiResource('notes', NotesController::class);


            // Tax Types
            //----------------------------------

            Route::apiResource('tax-types', TaxTypesController::class);


            // Roles
            //----------------------------------

            Route::get('abilities', AbilitiesController::class);

            Route::apiResource('roles', RolesController::class);
        });


        // Self Update
        //----------------------------------

        // Own-account endpoints (no ability needed, open to every role incl. the read-only Auditor): data export,
        // in-app account deletion (re-auth, grace period, cancel) and push device tokens.
        Route::get('/me/export', [AccountController::class, 'export'])->middleware('throttle:5,10,me-export');
        Route::get('/me/delete-request', [AccountController::class, 'deleteStatus']);
        Route::post('/me/delete-request', [AccountController::class, 'deleteRequest'])->middleware('throttle:5,10,me-delete');
        Route::post('/me/delete-request/cancel', [AccountController::class, 'cancelDelete'])->middleware('throttle:10,10,me-delete-cancel');
        Route::get('/me/devices', [DeviceController::class, 'index']);
        Route::post('/me/devices', [DeviceController::class, 'register'])->middleware('throttle:30,1,me-devices');
        Route::post('/me/devices/unregister', [DeviceController::class, 'unregister'])->middleware('throttle:30,1,me-devices-off');

        Route::get('/check/update', CheckVersionController::class);

        // In-place update steps write into the code tree: only registered on a developer machine
        // (UPDATES_ALLOW_IN_PLACE=true and APP_ENV=local). On production they do not exist (audit P2-4).
        if (\Crater\Support\Updates\UpdatesGuard::inPlaceAllowed()) {
            Route::post('/update/download', DownloadUpdateController::class);

            Route::post('/update/unzip', UnzipUpdateController::class);

            Route::post('/update/copy', CopyFilesController::class);

            Route::post('/update/delete', DeleteFilesController::class);

            Route::post('/update/migrate', MigrateUpdateController::class);

            Route::post('/update/finish', FinishUpdateController::class);
        }

        // Companies
        //-------------------------------------------------

        Route::post('companies', [CompaniesController::class, 'store']);

        Route::post('/transfer/ownership/{user}', [CompaniesController::class, 'transferOwnership']);

        Route::post('companies/delete', [CompaniesController::class, 'destroy']);

        Route::get('companies', [CompaniesController::class, 'getUserCompanies']);


        // Users
        //----------------------------------

        Route::post('/users/delete', [UsersController::class, 'delete']);

        Route::apiResource('/users', UsersController::class)->except(['destroy']); // delete = POST users/delete


        // Modules
        //----------------------------------

        Route::prefix('/modules')->group(function () {
            Route::get('/', ModulesController::class);

            // POST only: the install token must never travel in the URL (access logs, history, Referer)
            Route::post('/check', ApiTokenController::class);

            Route::post('/connect', ConnectModuleController::class);

            Route::post('/disconnect', DisconnectModuleController::class);

            Route::post('/refresh', RefreshModulesController::class);

            Route::get('/{module}', ModuleController::class);

            Route::post('/{module}/enable', EnableModuleController::class);

            Route::post('/{module}/disable', DisableModuleController::class);

            Route::post('/{module}/checkout', CheckoutModuleController::class);

            Route::post('/download', DownloadModuleController::class);

            Route::post('/upload', UploadModuleController::class);

            Route::post('/unzip', UnzipModuleController::class);

            Route::post('/copy', CopyModuleController::class);

            Route::post('/complete', CompleteModuleInstallationController::class);
        });
    });


    Route::prefix('/{company:slug}/customer')->group(function () {


        // Authentication & Password Reset
        //----------------------------------

        Route::group(['prefix' => 'auth'], function () {

            // Send reset password mail
            Route::post('password/email', [AuthForgotPasswordController::class, 'sendResetLinkEmail']);

            // handle reset password form process
            Route::post('reset/password', [AuthResetPasswordController::class, 'reset'])->name('customer.password.reset');
        });


        // Invoices, Estimates, Payments and Expenses endpoints
        //-------------------------------------------------------

        Route::middleware(['auth:customer', 'customer-portal'])->group(function () {
            Route::get('/bootstrap', CustomerBootstrapController::class);

            Route::get('/dashboard', CustomerDashboardController::class);

            Route::get('invoices', [CustomerInvoicesController::class, 'index']);

            Route::get('invoices/{id}', [CustomerInvoicesController::class, 'show']);

            Route::post('/estimate/{estimate}/status', CustomerAcceptEstimateController::class);

            Route::get('estimates', [ CustomerEstimatesController::class, 'index']);

            Route::get('estimates/{id}', [CustomerEstimatesController::class, 'show']);

            Route::get('payments', [CustomerPaymentsController::class, 'index']);

            Route::get('payments/{id}', [CustomerPaymentsController::class, 'show']);

            Route::get('/payment-method', PaymentMethodController::class);

            Route::get('expenses', [CustomerExpensesController::class, 'index']);

            Route::get('expenses/{id}', [CustomerExpensesController::class, 'show']);

            Route::post('/profile', [CustomerProfileController::class, 'updateProfile']);

            Route::get('/me', [CustomerProfileController::class, 'getUser']);

            Route::get('/countries', CountriesController::class);
        });
    });
});

Route::get('/cron', CronJobController::class)->middleware('cron-job');
