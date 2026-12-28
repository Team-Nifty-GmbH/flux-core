<?php

use FluxErp\Actions\Media\DownloadMultipleMedia;
use FluxErp\Actions\Printing;
use FluxErp\Actions\PushSubscription\UpsertPushSubscription;
use FluxErp\Http\Controllers\AuthController;
use FluxErp\Http\Controllers\CalendarEventController;
use FluxErp\Http\Controllers\CalendarSearchController;
use FluxErp\Http\Controllers\MentionableSearchController;
use FluxErp\Http\Controllers\PrivateMediaController;
use FluxErp\Http\Controllers\SearchController;
use FluxErp\Http\Middleware\SearchModelPermission;
use FluxErp\Http\Middleware\TrackVisits;
use FluxErp\Livewire\AbsenceRequest\AbsenceRequest;
use FluxErp\Livewire\Accounting\DirectDebit;
use FluxErp\Livewire\Accounting\FixedAsset;
use FluxErp\Livewire\Accounting\FixedAssets;
use FluxErp\Livewire\Accounting\LedgerBookings;
use FluxErp\Livewire\Accounting\Loan;
use FluxErp\Livewire\Accounting\Loans;
use FluxErp\Livewire\Accounting\MoneyTransfer;
use FluxErp\Livewire\Accounting\PaymentReminderRun;
use FluxErp\Livewire\Accounting\PaymentRunPreview;
use FluxErp\Livewire\Accounting\TransactionAssignments;
use FluxErp\Livewire\Accounting\TransactionList;
use FluxErp\Livewire\Auth\ForceTwoFactorSetup;
use FluxErp\Livewire\Auth\Login;
use FluxErp\Livewire\Auth\Logout;
use FluxErp\Livewire\Auth\ResetPassword;
use FluxErp\Livewire\Cart\Watchlists;
use FluxErp\Livewire\Contact\CommunicationList;
use FluxErp\Livewire\Contact\Contact;
use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Livewire\DataTables\AddressList;
use FluxErp\Livewire\DataTables\CommissionList;
use FluxErp\Livewire\DataTables\ContactList;
use FluxErp\Livewire\DataTables\OrderPositionList;
use FluxErp\Livewire\DataTables\PaymentRunList;
use FluxErp\Livewire\DataTables\PurchaseInvoiceList;
use FluxErp\Livewire\DataTables\TicketList;
use FluxErp\Livewire\Employee\Employee;
use FluxErp\Livewire\EmployeeDay\EmployeeDay;
use FluxErp\Livewire\Features\Calendar\Calendar;
use FluxErp\Livewire\HumanResources\AbsenceRequests;
use FluxErp\Livewire\HumanResources\AttendanceOverview;
use FluxErp\Livewire\HumanResources\Dashboard as HrDashboard;
use FluxErp\Livewire\HumanResources\EmployeeDays;
use FluxErp\Livewire\HumanResources\Employees;
use FluxErp\Livewire\HumanResources\PayrollRuns;
use FluxErp\Livewire\HumanResources\WorkTimes;
use FluxErp\Livewire\HumanResources\WorkTimeSurcharges;
use FluxErp\Livewire\Lead\Lead;
use FluxErp\Livewire\Lead\LeadList;
use FluxErp\Livewire\Mail\Mail;
use FluxErp\Livewire\Media\Media as MediaGrid;
use FluxErp\Livewire\Mobile\ShareTarget;
use FluxErp\Livewire\MyEmployeeProfile\MyAbsenceRequest;
use FluxErp\Livewire\MyEmployeeProfile\MyEmployeeDay;
use FluxErp\Livewire\MyEmployeeProfile\MyEmployeeProfile;
use FluxErp\Livewire\Order\CreateChildOrder;
use FluxErp\Livewire\Order\Order;
use FluxErp\Livewire\Order\OrderList;
use FluxErp\Livewire\Order\OrderListByOrderType;
use FluxErp\Livewire\PayrollRun\PayrollRun;
use FluxErp\Livewire\Product\ExpiringStockList;
use FluxErp\Livewire\Product\Product;
use FluxErp\Livewire\Product\ProductList;
use FluxErp\Livewire\Product\SerialNumber\SerialNumber;
use FluxErp\Livewire\Product\SerialNumber\SerialNumberList;
use FluxErp\Livewire\Project\Project;
use FluxErp\Livewire\Project\ProjectList;
use FluxErp\Livewire\Resource\ResourceList;
use FluxErp\Livewire\Resource\ResourceView;
use FluxErp\Livewire\Settings\AbsencePolicies;
use FluxErp\Livewire\Settings\AbsenceTypes;
use FluxErp\Livewire\Settings\AccountingSettings;
use FluxErp\Livewire\Settings\ActivityLogs;
use FluxErp\Livewire\Settings\ActivityLogSettings;
use FluxErp\Livewire\Settings\AddressTypes;
use FluxErp\Livewire\Settings\BankConnections;
use FluxErp\Livewire\Settings\BlockedFiles;
use FluxErp\Livewire\Settings\Categories;
use FluxErp\Livewire\Settings\CoreSettings;
use FluxErp\Livewire\Settings\Countries;
use FluxErp\Livewire\Settings\CountryRegions;
use FluxErp\Livewire\Settings\Currencies;
use FluxErp\Livewire\Settings\DiscountGroups;
use FluxErp\Livewire\Settings\DocumentTypes;
use FluxErp\Livewire\Settings\EmailTemplates;
use FluxErp\Livewire\Settings\EmployeeDepartments;
use FluxErp\Livewire\Settings\FailedJobs;
use FluxErp\Livewire\Settings\Holidays;
use FluxErp\Livewire\Settings\Industries;
use FluxErp\Livewire\Settings\Languages;
use FluxErp\Livewire\Settings\LeadLossReasons;
use FluxErp\Livewire\Settings\LeadStates;
use FluxErp\Livewire\Settings\LedgerAccounts;
use FluxErp\Livewire\Settings\Locations;
use FluxErp\Livewire\Settings\Logs;
use FluxErp\Livewire\Settings\MailAccounts;
use FluxErp\Livewire\Settings\MailSettings;
use FluxErp\Livewire\Settings\Notifications;
use FluxErp\Livewire\Settings\OrderTypes;
use FluxErp\Livewire\Settings\PaymentReminderTexts;
use FluxErp\Livewire\Settings\PaymentTypes;
use FluxErp\Livewire\Settings\Permissions;
use FluxErp\Livewire\Settings\Plugins;
use FluxErp\Livewire\Settings\PriceLists;
use FluxErp\Livewire\Settings\Printers;
use FluxErp\Livewire\Settings\PrintJobs;
use FluxErp\Livewire\Settings\ProductConfigurationGroups;
use FluxErp\Livewire\Settings\ProductOptionGroups;
use FluxErp\Livewire\Settings\ProductPropertyGroups;
use FluxErp\Livewire\Settings\Profile;
use FluxErp\Livewire\Settings\QueueMonitor;
use FluxErp\Livewire\Settings\RecordOrigins;
use FluxErp\Livewire\Settings\ReminderSettings;
use FluxErp\Livewire\Settings\Scheduling;
use FluxErp\Livewire\Settings\SearchSettings;
use FluxErp\Livewire\Settings\SecuritySettings;
use FluxErp\Livewire\Settings\SerialNumberRanges;
use FluxErp\Livewire\Settings\Settings;
use FluxErp\Livewire\Settings\StorageAreas;
use FluxErp\Livewire\Settings\SubscriptionSettings;
use FluxErp\Livewire\Settings\System;
use FluxErp\Livewire\Settings\Tags;
use FluxErp\Livewire\Settings\Targets;
use FluxErp\Livewire\Settings\Tenants;
use FluxErp\Livewire\Settings\TicketSettings;
use FluxErp\Livewire\Settings\TicketTypes;
use FluxErp\Livewire\Settings\Tokens;
use FluxErp\Livewire\Settings\Units;
use FluxErp\Livewire\Settings\UserEdit;
use FluxErp\Livewire\Settings\Users;
use FluxErp\Livewire\Settings\VacationBlackouts;
use FluxErp\Livewire\Settings\VacationCarryoverRules;
use FluxErp\Livewire\Settings\VatRates;
use FluxErp\Livewire\Settings\WageTypes;
use FluxErp\Livewire\Settings\Warehouses;
use FluxErp\Livewire\Settings\WorkTimeModel;
use FluxErp\Livewire\Settings\WorkTimeModels;
use FluxErp\Livewire\Settings\WorkTimeSurchargeTypes;
use FluxErp\Livewire\Settings\WorkTimeTypes;
use FluxErp\Livewire\Task\Task;
use FluxErp\Livewire\Task\TaskList;
use FluxErp\Livewire\Ticket\Ticket;
use FluxErp\Models\Address;
use FluxErp\Models\Media;
use FluxErp\Support\MediaLibrary\ContentDisposition;
use FluxErp\Support\MediaLibrary\MediaAccess;
use FluxErp\Support\MediaLibrary\StreamedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use TeamNiftyGmbH\DataTable\Controllers\IconController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/
Route::middleware('web')
    ->domain(config('flux.flux_url'))
    ->group(function (): void {
        Route::get('/icons/{name}/{variant?}', IconController::class)
            ->where('variant', '(outline|solid)')
            ->name('icons');
        Route::middleware(['guest:web'])->group(function (): void {
            Route::get('/login', Login::class)
                ->name('login');
            Route::post('/login', [AuthController::class, 'authenticateWeb']);
            Route::get('/reset-password', ResetPassword::class)
                ->name('password.reset');
        });
        Route::post('/logout', Logout::class)
            ->name('logout');

        Route::middleware('auth:web')->group(function (): void {
            Route::get('/two-factor/setup', ForceTwoFactorSetup::class)
                ->name('two-factor.setup');
        });

        Route::middleware(['auth:web', '2fa.setup', 'permission'])->group(function (): void {
            Route::get('/', Dashboard::class)->name('dashboard');

            Route::get('/mobile/share-target', ShareTarget::class)->name('mobile.share-target');

            Route::get('/user/private-storage/{path}', function (string $path) {
                $owner = private_storage_folder(auth()->user()->getMorphClass() . ':' . auth()->id());

                abort_unless(
                    preg_match('#^(exports|documents)/' . preg_quote($owner, '#') . '/(?!\.\.?$)[^/\\\\]+$#', $path),
                    404
                );

                return response()
                    ->file(
                        Storage::path($path),
                        [
                            'Content-Disposition' => 'attachment; filename="' . basename($path) . '"',
                        ]
                    );
            })
                ->where('path', '.*')
                ->name('private-storage');

            Route::middleware(TrackVisits::class)->group(function (): void {
                Route::get('/mail', Mail::class)->name('mail');
                Route::get('/calendars', Calendar::class)->name('calendars');

                Route::name('contacts.')->prefix('contacts')
                    ->group(function (): void {
                        Route::get('/contacts', ContactList::class)->name('contacts');
                        Route::get('/contacts/{id?}', Contact::class)->where('id', '[0-9]+')->name('id?')
                            ->metadata(['model' => 'contact']);
                        Route::get('/addresses', AddressList::class)->name('addresses');
                        Route::get('/communications', CommunicationList::class)->name('communications');
                    });
                Route::get(
                    '/address/{address}',
                    fn (Address $address) => redirect()
                        ->route(
                            'contacts.id?',
                            [
                                'id' => $address->contact_id,
                                'address' => $address->getKey(),
                            ]
                        )
                )
                    ->name('address.id');

                Route::name('sales.')
                    ->prefix('sales')
                    ->group(function (): void {
                        Route::get('/leads', LeadList::class)->name('leads');
                        Route::get('/leads/{id}', Lead::class)->where('id', '[0-9]+')->name('lead.id')
                            ->metadata(['model' => 'lead']);
                    });

                Route::name('orders.')
                    ->prefix('orders')
                    ->group(function (): void {
                        Route::get('/list', OrderList::class)->name('orders');
                        Route::get('/list/{orderType}', OrderListByOrderType::class)->name('order-type')
                            ->metadata(['title' => 'Orders', 'model' => 'order_type']);
                        Route::get('/order-positions/list', OrderPositionList::class)->name('order-positions');
                        Route::get('/create-child-order', CreateChildOrder::class)->name('create-child-order');
                        Route::get('/{id}', Order::class)->where('id', '[0-9]+')->name('id')
                            ->metadata(['model' => 'order']);
                    });

                Route::get('/tasks', TaskList::class)->name('tasks');
                Route::get('/tasks/{id}', Task::class)->where('id', '[0-9]+')->name('tasks.id')
                    ->metadata(['model' => 'task']);
                Route::get('/tickets', TicketList::class)->name('tickets');
                Route::get('/tickets/{id}', Ticket::class)->where('id', '[0-9]+')->name('tickets.id')
                    ->metadata(['model' => 'ticket']);
                Route::get('/projects', ProjectList::class)->name('projects');
                Route::get('/projects/{id}', Project::class)->where('id', '[0-9]+')->name('projects.id')
                    ->metadata(['model' => 'project']);

                Route::name('products.')->prefix('products')
                    ->group(function (): void {
                        Route::get('/expiring-stock', ExpiringStockList::class)->name('expiring-stock');
                        Route::get('/list', ProductList::class)->name('products');
                        Route::get('/serial-numbers', SerialNumberList::class)->name('serial-numbers');
                        Route::get('/serial-numbers/{id?}', SerialNumber::class)->where('id', '[0-9]+')->name('serial-numbers.id?')
                            ->metadata(['model' => 'serial_number']);
                        Route::get('/{id}', Product::class)->where('id', '[0-9]+')->name('id')
                            ->metadata(['model' => 'product']);
                    });

                Route::name('resources.')->prefix('resources')
                    ->group(function (): void {
                        Route::get('/', ResourceList::class)->name('resources');
                        Route::get('/{id?}', ResourceView::class)->where('id', '[0-9]+')->name('id?');
                    });

                Route::name('human-resources.')->prefix('human-resources')
                    ->group(function (): void {
                        Route::get('/absence-requests', AbsenceRequests::class)
                            ->name('absence-requests');
                        Route::get('/absence-requests/{id}', AbsenceRequest::class)->where('id', '[0-9]+')
                            ->name('absence-requests.show')
                            ->metadata(['model' => 'absence_request']);

                        Route::get('/attendance-overview', AttendanceOverview::class)
                            ->name('attendance-overview');

                        Route::get('/dashboard', HrDashboard::class)->name('dashboard');

                        Route::get('/employee-days', EmployeeDays::class)
                            ->name('employee-days');
                        Route::get('/employee-days/{id}', EmployeeDay::class)->where('id', '[0-9]+')
                            ->name('employee-days.show')
                            ->metadata(['model' => 'employee_day']);

                        Route::get('/employees', Employees::class)->name('employees');
                        Route::get('/employees/{id}', Employee::class)->where('id', '[0-9]+')->name('employees.id')
                            ->metadata(['model' => 'employee']);

                        Route::get('/my-employee-profile', MyEmployeeProfile::class)
                            ->name('my-employee-profile');
                        Route::get('/my-employee-profile/employee-day/{id}', MyEmployeeDay::class)->where('id', '[0-9]+')
                            ->name('my-employee-profile.my-employee-day')
                            ->metadata(['model' => 'employee_day']);
                        Route::get('/my-employee-profile/absence-request/{id}', MyAbsenceRequest::class)->where('id', '[0-9]+')
                            ->name('my-employee-profile.my-absence-request')
                            ->metadata(['model' => 'absence_request']);

                        Route::get('/payroll-runs', PayrollRuns::class)->name('payroll-runs');
                        Route::get('/payroll-runs/{id}', PayrollRun::class)->where('id', '[0-9]+')
                            ->name('payroll-runs.show')
                            ->metadata(['model' => 'payroll_run']);

                        Route::get('/work-time-surcharges', WorkTimeSurcharges::class)->name('work-time-surcharges');
                        Route::get('/work-times', WorkTimes::class)->name('work-times');
                    });

                Route::name('accounting.')->prefix('accounting')
                    ->group(function (): void {
                        Route::get('/commissions', CommissionList::class)->name('commissions');
                        Route::get('/fixed-assets', FixedAssets::class)->name('fixed-assets');
                        Route::get('/fixed-assets/{id}', FixedAsset::class)->where('id', '[0-9]+')
                            ->name('fixed-assets.id')
                            ->metadata(['model' => 'fixed_asset']);
                        Route::get('/ledger-bookings', LedgerBookings::class)->name('ledger-bookings');
                        Route::get('/loans', Loans::class)->name('loans');
                        Route::get('/loans/{id}', Loan::class)->where('id', '[0-9]+')->name('loans.id')
                            ->metadata(['model' => 'loan']);
                        Route::get('/payment-reminder-run', PaymentReminderRun::class)->name('payment-reminder-run');
                        Route::get('/purchase-invoices', PurchaseInvoiceList::class)->name('purchase-invoices');
                        Route::get('/transactions', TransactionList::class)->name('transactions');
                        Route::get('/transaction-assignments', TransactionAssignments::class)
                            ->name('transaction-assignments');
                        Route::get('/direct-debit', DirectDebit::class)->name('direct-debit');
                        Route::get('/money-transfer', MoneyTransfer::class)->name('money-transfer');
                        Route::get('/payment-run-preview', PaymentRunPreview::class)->name('payment-run-preview');
                        Route::get('/payment-runs', PaymentRunList::class)->name('payment-runs');
                    });

                Route::get('/my-profile', Profile::class)->name('my-profile');

                Route::get('/settings', Settings::class)->name('settings');
                Route::name('settings.')->prefix('settings')
                    ->group(function (): void {
                        Route::get('/absence-policies', AbsencePolicies::class)->name('absence-policies');
                        Route::get('/absence-types', AbsenceTypes::class)->name('absence-types');
                        Route::get('/accounting-settings', AccountingSettings::class)->name('accounting-settings');
                        Route::get('/activity-log-settings', ActivityLogSettings::class)->name('activity-log-settings');
                        Route::get('/activity-logs', ActivityLogs::class)->name('activity-logs');
                        Route::get('/address-types', AddressTypes::class)->name('address-types');
                        Route::get('/bank-connections', BankConnections::class)->name('bank-connections');
                        Route::get('/blocked-files', BlockedFiles::class)->name('blocked-files');
                        Route::get('/categories', Categories::class)->name('categories');
                        Route::get('/core-settings', CoreSettings::class)->name('core-settings');
                        Route::get('/countries', Countries::class)->name('countries');
                        Route::get('/country-regions', CountryRegions::class)->name('country-regions');
                        Route::get('/currencies', Currencies::class)->name('currencies');
                        Route::get('/discount-groups', DiscountGroups::class)->name('discount-groups');
                        Route::get('/document-types', DocumentTypes::class)->name('document-types');
                        Route::get('/email-templates', EmailTemplates::class)->name('email-templates');
                        Route::get('/employee-departments', EmployeeDepartments::class)->name('employee-departments');
                        Route::get('/failed-jobs', FailedJobs::class)->name('failed-jobs');
                        Route::get('/holidays', Holidays::class)->name('holidays');
                        Route::get('/industries', Industries::class)->name('industries');
                        Route::get('/languages', Languages::class)->name('languages');
                        Route::get('/lead-loss-reasons', LeadLossReasons::class)->name('lead-loss-reasons');
                        Route::get('/lead-states', LeadStates::class)->name('lead-states');
                        Route::get('/ledger-accounts', LedgerAccounts::class)->name('ledger-accounts');
                        Route::get('/locations', Locations::class)->name('locations');
                        Route::get('/logs', Logs::class)->name('logs');
                        Route::get('/mail-accounts', MailAccounts::class)->name('mail-accounts');
                        Route::get('/mail-settings', MailSettings::class)->name('mail-settings');
                        Route::get('/notifications', Notifications::class)->name('notifications');
                        Route::get('/order-types', OrderTypes::class)->name('order-types');
                        Route::get('/payment-reminder-texts', PaymentReminderTexts::class)->name('payment-reminder-texts');
                        Route::get('/payment-types', PaymentTypes::class)->name('payment-types');
                        Route::get('/permissions', Permissions::class)->name('permissions');
                        Route::get('/plugins', Plugins::class)->name('plugins');
                        Route::get('/price-lists', PriceLists::class)->name('price-lists');
                        Route::get('/print-jobs', PrintJobs::class)->name('print-jobs');
                        Route::get('/printers', Printers::class)->name('printers');
                        Route::get(
                            '/product-configuration-groups',
                            ProductConfigurationGroups::class
                        )
                            ->name('product-configuration-groups');
                        Route::get('/product-option-groups', ProductOptionGroups::class)->name('product-option-groups');
                        Route::get('/product-properties', ProductPropertyGroups::class)->name('product-properties');
                        Route::get('/queue-monitor', QueueMonitor::class)->name('queue-monitor');
                        Route::get('/record-origins', RecordOrigins::class)->name('record-origins');
                        Route::get('/reminder-settings', ReminderSettings::class)->name('reminder-settings');
                        Route::get('/scheduling', Scheduling::class)->name('scheduling');
                        Route::get('/search-settings', SearchSettings::class)->name('search-settings');
                        Route::get('/security-settings', SecuritySettings::class)->name('security-settings');
                        Route::get('/serial-number-ranges', SerialNumberRanges::class)->name('serial-number-ranges');
                        Route::get('/storage-areas', StorageAreas::class)->name('storage-areas');
                        Route::get('/subscription-settings', SubscriptionSettings::class)->name('subscription-settings');
                        Route::get('/system', System::class)->name('system');
                        Route::get('/tags', Tags::class)->name('tags');
                        Route::get('/targets', Targets::class)->name('targets');
                        Route::get('/tenants', Tenants::class)->name('tenants');
                        Route::get('/ticket-settings', TicketSettings::class)->name('ticket-settings');
                        Route::get('/ticket-types', TicketTypes::class)->name('ticket-types');
                        Route::get('/tokens', Tokens::class)->name('tokens');
                        Route::get('/units', Units::class)->name('units');
                        Route::get('/users', Users::class)->name('users');
                        Route::get('/users/{user}', UserEdit::class)->name('users.edit');
                        Route::get('/vacation-blackouts', VacationBlackouts::class)->name('vacation-blackouts');
                        Route::get('/vacation-carryover-rules', VacationCarryoverRules::class)->name('vacation-carryover-rules');
                        Route::get('/vat-rates', VatRates::class)->name('vat-rates');
                        Route::get('/wage-types', WageTypes::class)->name('wage-types');
                        Route::get('/warehouses', Warehouses::class)->name('warehouses');
                        Route::get('/work-time-model/{id}', WorkTimeModel::class)->where('id', '[0-9]+')->name('work-time-model')
                            ->metadata(['model' => 'work_time_model']);
                        Route::get('/work-time-models', WorkTimeModels::class)->name('work-time-models');
                        Route::get('/work-time-surcharge-types', WorkTimeSurchargeTypes::class)->name('work-time-surcharge-types');
                        Route::get('/work-time-types', WorkTimeTypes::class)->name('work-time-types');
                    });

                Route::get('/media', MediaGrid::class)
                    ->name('media-grid');

                Route::get('/watchlists', Watchlists::class)
                    ->name('watchlists');
            });

            Route::post('/push-subscription', UpsertPushSubscription::class);

            Route::get('/media/{media}/{filename}', function (Media $media) {
                abort_unless($media->model()->exists(), 404);
                abort_unless(resolve_static(MediaAccess::class, 'allows', ['media' => $media]), 403);

                return $media;
            })->name('media');
        });

        Route::middleware(['auth:web', '2fa.setup'])->group(function (): void {
            Route::post('/search/mentionable', MentionableSearchController::class)
                ->name('search.mentionable');
            Route::any('/search/{model?}', SearchController::class)
                ->where('model', '(.*)')
                ->middleware(SearchModelPermission::class)
                ->name('search');
            Route::any('/calendar-search', CalendarSearchController::class)
                ->name('calendar-search');
            Route::post('/calendar-events', [CalendarEventController::class, 'getEvents'])
                ->name('calendar-events');
            Route::match(['get', 'post'], '/print/render', Printing::class)
                ->defaults('html', true)
                ->defaults('preview', false)
                ->name('print.render');
            Route::match(['get', 'post'], '/print/pdf', Printing::class)
                ->defaults('html', false);
        });

        Route::middleware('media.signed')->group(function (): void {
            Route::get('/media-private/{media}/{filename}', PrivateMediaController::class)
                ->name('media.private');

            Route::get('/media/{media}', function (Media $media) {
                $isDownload = request()->boolean('download');
                $disposition = ContentDisposition::make(
                    $isDownload
                        ? HeaderUtils::DISPOSITION_ATTACHMENT
                        : HeaderUtils::DISPOSITION_INLINE,
                    $media->file_name,
                );

                $disk = Storage::disk($media->disk);
                $path = $media->getPathRelativeToRoot();

                abort_unless($disk->exists($path), 404);

                // The temporary url of a local disk ignores ResponseContentDisposition and always serves inline.
                $streamsDownload = $isDownload && $media->getDiskDriverName() === 'local';

                if (! $streamsDownload && $disk->providesTemporaryUrls()) {
                    return redirect()->away(
                        $disk->temporaryUrl(
                            $path,
                            now()->addMinutes(5),
                            ['ResponseContentDisposition' => $disposition],
                        )
                    );
                }

                return StreamedFile::response(
                    $disk,
                    $path,
                    $media->file_name,
                    ['Content-Disposition' => $disposition],
                );
            })
                ->name('media.show');
        });

        Route::middleware('signed')->group(function (): void {
            Route::get('/media-collection-download/{token}', function (string $token) {
                $payload = Crypt::decrypt($token);

                $stream = DownloadMultipleMedia::make(data_get($payload, 'data') ?? [])
                    ->checkPermission()
                    ->validate()
                    ->execute();

                return response()->streamDownload(
                    fn () => $stream->getZipStream(),
                    Str::finish((string) (data_get($payload, 'name') ?? 'media'), '.zip'),
                    ['Content-Type' => 'application/zip'],
                );
            })
                ->name('media-collection.download');
        });
    });
