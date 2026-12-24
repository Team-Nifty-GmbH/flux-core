<?php

namespace FluxErp\Providers;

use FluxErp\Models\AbsencePolicy;
use FluxErp\Models\AbsenceRequest;
use FluxErp\Models\AbsenceType;
use FluxErp\Models\Activity;
use FluxErp\Models\Address;
use FluxErp\Models\AddressType;
use FluxErp\Models\AttributeTranslation;
use FluxErp\Models\BankConnection;
use FluxErp\Models\BlockedFile;
use FluxErp\Models\Calendar;
use FluxErp\Models\CalendarEvent;
use FluxErp\Models\CalendarUserSetting;
use FluxErp\Models\Cart;
use FluxErp\Models\CartItem;
use FluxErp\Models\Category;
use FluxErp\Models\Comment;
use FluxErp\Models\Commission;
use FluxErp\Models\CommissionRate;
use FluxErp\Models\Communication;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\ContactOption;
use FluxErp\Models\Country;
use FluxErp\Models\CountryRegion;
use FluxErp\Models\Currency;
use FluxErp\Models\DeviceToken;
use FluxErp\Models\Discount;
use FluxErp\Models\DiscountGroup;
use FluxErp\Models\DocumentType;
use FluxErp\Models\EmailTemplate;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeBalanceAdjustment;
use FluxErp\Models\EmployeeChangeRequest;
use FluxErp\Models\EmployeeDay;
use FluxErp\Models\EmployeeDepartment;
use FluxErp\Models\EventSubscription;
use FluxErp\Models\FailedJob;
use FluxErp\Models\Favorite;
use FluxErp\Models\FixedAsset;
use FluxErp\Models\FixedAssetDepreciation;
use FluxErp\Models\Holiday;
use FluxErp\Models\Industry;
use FluxErp\Models\JobBatch;
use FluxErp\Models\Language;
use FluxErp\Models\Lead;
use FluxErp\Models\LeadLossReason;
use FluxErp\Models\LeadState;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\LedgerBooking;
use FluxErp\Models\Loan;
use FluxErp\Models\LoanExtraRepayment;
use FluxErp\Models\LoanInstallment;
use FluxErp\Models\Location;
use FluxErp\Models\Log;
use FluxErp\Models\Lot;
use FluxErp\Models\MailAccount;
use FluxErp\Models\MailFolder;
use FluxErp\Models\Media;
use FluxErp\Models\MediaFolder;
use FluxErp\Models\Mention;
use FluxErp\Models\Notification;
use FluxErp\Models\NotificationSetting;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentReminder;
use FluxErp\Models\PaymentReminderText;
use FluxErp\Models\PaymentRun;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PayrollRun;
use FluxErp\Models\PayrollRunAbsence;
use FluxErp\Models\PayrollRunLine;
use FluxErp\Models\Permission;
use FluxErp\Models\Pivots\AbsencePolicyAbsenceType;
use FluxErp\Models\Pivots\AbsenceRequestEmployeeDay;
use FluxErp\Models\Pivots\AbsenceRequestSubstitute;
use FluxErp\Models\Pivots\AddressAddressType;
use FluxErp\Models\Pivots\AddressAddressTypeOrder;
use FluxErp\Models\Pivots\AddressProduct;
use FluxErp\Models\Pivots\AddressSerialNumber;
use FluxErp\Models\Pivots\AddressTypeTenant;
use FluxErp\Models\Pivots\BankConnectionTenant;
use FluxErp\Models\Pivots\BundleProductProduct;
use FluxErp\Models\Pivots\Calendarable;
use FluxErp\Models\Pivots\Categorizable;
use FluxErp\Models\Pivots\CategoryPriceList;
use FluxErp\Models\Pivots\Communicatable;
use FluxErp\Models\Pivots\ContactDiscount;
use FluxErp\Models\Pivots\ContactDiscountGroup;
use FluxErp\Models\Pivots\ContactIndustry;
use FluxErp\Models\Pivots\ContactTenant;
use FluxErp\Models\Pivots\DiscountDiscountGroup;
use FluxErp\Models\Pivots\EmployeeDayWorkTime;
use FluxErp\Models\Pivots\EmployeeDepartmentVacationBlackout;
use FluxErp\Models\Pivots\EmployeeVacationBlackout;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Models\Pivots\HolidayLocation;
use FluxErp\Models\Pivots\JobBatchable;
use FluxErp\Models\Pivots\LedgerAccountTransaction;
use FluxErp\Models\Pivots\LoanInstallmentTransaction;
use FluxErp\Models\Pivots\LocationVacationBlackout;
use FluxErp\Models\Pivots\MailAccountUser;
use FluxErp\Models\Pivots\MediaFolderModel;
use FluxErp\Models\Pivots\OrderPaymentRun;
use FluxErp\Models\Pivots\OrderPositionStockPosting;
use FluxErp\Models\Pivots\OrderPositionTask;
use FluxErp\Models\Pivots\OrderProject;
use FluxErp\Models\Pivots\OrderSchedule;
use FluxErp\Models\Pivots\OrderTransaction;
use FluxErp\Models\Pivots\OrderTypeTenant;
use FluxErp\Models\Pivots\OrderUser;
use FluxErp\Models\Pivots\PaymentTypeTenant;
use FluxErp\Models\Pivots\PrinterUser;
use FluxErp\Models\Pivots\ProductConfigurationRuleItem;
use FluxErp\Models\Pivots\ProductCrossSellingProduct;
use FluxErp\Models\Pivots\ProductProductConfigurationGroup;
use FluxErp\Models\Pivots\ProductProductOption;
use FluxErp\Models\Pivots\ProductProductProperty;
use FluxErp\Models\Pivots\ProductSupplier;
use FluxErp\Models\Pivots\ProductTenant;
use FluxErp\Models\Pivots\QueueMonitorable;
use FluxErp\Models\Pivots\TargetUser;
use FluxErp\Models\Pivots\TaskUser;
use FluxErp\Models\Pivots\TenantUser;
use FluxErp\Models\Pivots\TicketUser;
use FluxErp\Models\Price;
use FluxErp\Models\PriceList;
use FluxErp\Models\Printer;
use FluxErp\Models\PrintJob;
use FluxErp\Models\Product;
use FluxErp\Models\ProductConfigurationDefault;
use FluxErp\Models\ProductConfigurationGroup;
use FluxErp\Models\ProductConfigurationGroupItem;
use FluxErp\Models\ProductConfigurationRule;
use FluxErp\Models\ProductCrossSelling;
use FluxErp\Models\ProductOption;
use FluxErp\Models\ProductOptionGroup;
use FluxErp\Models\ProductProperty;
use FluxErp\Models\ProductPropertyGroup;
use FluxErp\Models\Project;
use FluxErp\Models\PurchaseInvoice;
use FluxErp\Models\PurchaseInvoicePosition;
use FluxErp\Models\PushSubscription;
use FluxErp\Models\QueueMonitor;
use FluxErp\Models\RebateAgreement;
use FluxErp\Models\RecordOrigin;
use FluxErp\Models\Resource;
use FluxErp\Models\ResourceBooking;
use FluxErp\Models\Role;
use FluxErp\Models\SalaryComponent;
use FluxErp\Models\Schedule;
use FluxErp\Models\SepaMandate;
use FluxErp\Models\SerialNumber;
use FluxErp\Models\SerialNumberRange;
use FluxErp\Models\Snapshot;
use FluxErp\Models\StockPosting;
use FluxErp\Models\StorageArea;
use FluxErp\Models\Tag;
use FluxErp\Models\Target;
use FluxErp\Models\Task;
use FluxErp\Models\Tenant;
use FluxErp\Models\Ticket;
use FluxErp\Models\TicketType;
use FluxErp\Models\Token;
use FluxErp\Models\Transaction;
use FluxErp\Models\Unit;
use FluxErp\Models\User;
use FluxErp\Models\VacationBlackout;
use FluxErp\Models\VacationCarryoverRule;
use FluxErp\Models\VatRate;
use FluxErp\Models\WageType;
use FluxErp\Models\Warehouse;
use FluxErp\Models\Widget;
use FluxErp\Models\WorkTime;
use FluxErp\Models\WorkTimeModel;
use FluxErp\Models\WorkTimeModelSchedule;
use FluxErp\Models\WorkTimeSurcharge;
use FluxErp\Models\WorkTimeSurchargeType;
use FluxErp\Models\WorkTimeType;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class MorphMapServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Relation::enforceMorphMap([
            'absence_policy' => AbsencePolicy::class,
            'absence_request' => AbsenceRequest::class,
            'absence_type' => AbsenceType::class,
            'activity' => Activity::class,
            'address' => Address::class,
            'address_type' => AddressType::class,
            'attribute_translation' => AttributeTranslation::class,
            'bank_connection' => BankConnection::class,
            'blocked_file' => BlockedFile::class,
            'calendar' => Calendar::class,
            'calendar_event' => CalendarEvent::class,
            'calendar_user_setting' => CalendarUserSetting::class,
            'cart' => Cart::class,
            'cart_item' => CartItem::class,
            'category' => Category::class,
            'comment' => Comment::class,
            'commission' => Commission::class,
            'commission_rate' => CommissionRate::class,
            'communication' => Communication::class,
            'contact' => Contact::class,
            'contact_bank_connection' => ContactBankConnection::class,
            'contact_option' => ContactOption::class,
            'country' => Country::class,
            'country_region' => CountryRegion::class,
            'currency' => Currency::class,
            'device_token' => DeviceToken::class,
            'discount' => Discount::class,
            'discount_group' => DiscountGroup::class,
            'document_type' => DocumentType::class,
            'email_template' => EmailTemplate::class,
            'employee' => Employee::class,
            'employee_balance_adjustment' => EmployeeBalanceAdjustment::class,
            'employee_change_request' => EmployeeChangeRequest::class,
            'employee_day' => EmployeeDay::class,
            'employee_department' => EmployeeDepartment::class,
            'event_subscription' => EventSubscription::class,
            'failed_job' => FailedJob::class,
            'favorite' => Favorite::class,
            'fixed_asset' => FixedAsset::class,
            'fixed_asset_depreciation' => FixedAssetDepreciation::class,
            'holiday' => Holiday::class,
            'industry' => Industry::class,
            'job_batch' => JobBatch::class,
            'language' => Language::class,
            'lead' => Lead::class,
            'lead_loss_reason' => LeadLossReason::class,
            'lead_state' => LeadState::class,
            'ledger_account' => LedgerAccount::class,
            'ledger_booking' => LedgerBooking::class,
            'loan' => Loan::class,
            'loan_extra_repayment' => LoanExtraRepayment::class,
            'loan_installment' => LoanInstallment::class,
            'location' => Location::class,
            'log' => Log::class,
            'lot' => Lot::class,
            'mail_account' => MailAccount::class,
            'mail_folder' => MailFolder::class,
            'media' => Media::class,
            'media_folder' => MediaFolder::class,
            'mention' => Mention::class,
            'notification' => Notification::class,
            'database_notification' => Notification::class,
            'notification_setting' => NotificationSetting::class,
            'order' => Order::class,
            'order_position' => OrderPosition::class,
            'order_type' => OrderType::class,
            'payment_reminder' => PaymentReminder::class,
            'payment_reminder_text' => PaymentReminderText::class,
            'payment_run' => PaymentRun::class,
            'payment_type' => PaymentType::class,
            'payroll_run' => PayrollRun::class,
            'payroll_run_absence' => PayrollRunAbsence::class,
            'payroll_run_line' => PayrollRunLine::class,
            'permission' => Permission::class,
            'price' => Price::class,
            'price_list' => PriceList::class,
            'print_job' => PrintJob::class,
            'printer' => Printer::class,
            'product' => Product::class,
            'product_configuration_default' => ProductConfigurationDefault::class,
            'product_configuration_group' => ProductConfigurationGroup::class,
            'product_configuration_group_item' => ProductConfigurationGroupItem::class,
            'product_configuration_rule' => ProductConfigurationRule::class,
            'product_cross_selling' => ProductCrossSelling::class,
            'product_option' => ProductOption::class,
            'product_option_group' => ProductOptionGroup::class,
            'product_property' => ProductProperty::class,
            'product_property_group' => ProductPropertyGroup::class,
            'project' => Project::class,
            'purchase_invoice' => PurchaseInvoice::class,
            'purchase_invoice_position' => PurchaseInvoicePosition::class,
            'push_subscription' => PushSubscription::class,
            'queue_monitor' => QueueMonitor::class,
            'rebate_agreement' => RebateAgreement::class,
            'record_origin' => RecordOrigin::class,
            'resource' => Resource::class,
            'resource_booking' => ResourceBooking::class,
            'role' => Role::class,
            'salary_component' => SalaryComponent::class,
            'schedule' => Schedule::class,
            'sepa_mandate' => SepaMandate::class,
            'serial_number' => SerialNumber::class,
            'serial_number_range' => SerialNumberRange::class,
            'snapshot' => Snapshot::class,
            'stock_posting' => StockPosting::class,
            'storage_area' => StorageArea::class,
            'tag' => Tag::class,
            'target' => Target::class,
            'task' => Task::class,
            'tenant' => Tenant::class,
            'ticket' => Ticket::class,
            'ticket_type' => TicketType::class,
            'token' => Token::class,
            'transaction' => Transaction::class,
            'unit' => Unit::class,
            'user' => User::class,
            'vacation_blackout' => VacationBlackout::class,
            'vacation_carryover_rule' => VacationCarryoverRule::class,
            'vat_rate' => VatRate::class,
            'wage_type' => WageType::class,
            'warehouse' => Warehouse::class,
            'widget' => Widget::class,
            'work_time' => WorkTime::class,
            'work_time_model' => WorkTimeModel::class,
            'work_time_model_schedule' => WorkTimeModelSchedule::class,
            'work_time_surcharge' => WorkTimeSurcharge::class,
            'work_time_surcharge_type' => WorkTimeSurchargeType::class,
            'work_time_type' => WorkTimeType::class,

            'absence_policy_absence_type' => AbsencePolicyAbsenceType::class,
            'absence_request_employee_day' => AbsenceRequestEmployeeDay::class,
            'absence_request_substitute' => AbsenceRequestSubstitute::class,
            'address_address_type' => AddressAddressType::class,
            'address_address_type_order' => AddressAddressTypeOrder::class,
            'address_product' => AddressProduct::class,
            'address_serial_number' => AddressSerialNumber::class,
            'address_type_tenant' => AddressTypeTenant::class,
            'bank_connection_tenant' => BankConnectionTenant::class,
            'bundle_product_product' => BundleProductProduct::class,
            'calendarable' => Calendarable::class,
            'categorizable' => Categorizable::class,
            'category_price_list' => CategoryPriceList::class,
            'communicatable' => Communicatable::class,
            'contact_discount' => ContactDiscount::class,
            'contact_discount_group' => ContactDiscountGroup::class,
            'contact_industry' => ContactIndustry::class,
            'contact_tenant' => ContactTenant::class,
            'discount_discount_group' => DiscountDiscountGroup::class,
            'employee_day_work_time' => EmployeeDayWorkTime::class,
            'employee_department_vacation_blackout' => EmployeeDepartmentVacationBlackout::class,
            'employee_vacation_blackout' => EmployeeVacationBlackout::class,
            'employee_work_time_model' => EmployeeWorkTimeModel::class,
            'holiday_location' => HolidayLocation::class,
            'job_batchable' => JobBatchable::class,
            'ledger_account_transaction' => LedgerAccountTransaction::class,
            'loan_installment_transaction' => LoanInstallmentTransaction::class,
            'location_vacation_blackout' => LocationVacationBlackout::class,
            'mail_account_user' => MailAccountUser::class,
            'media_folder_model' => MediaFolderModel::class,
            'order_payment_run' => OrderPaymentRun::class,
            'order_position_stock_posting' => OrderPositionStockPosting::class,
            'order_position_task' => OrderPositionTask::class,
            'order_project' => OrderProject::class,
            'order_schedule' => OrderSchedule::class,
            'order_transaction' => OrderTransaction::class,
            'order_type_tenant' => OrderTypeTenant::class,
            'order_user' => OrderUser::class,
            'payment_type_tenant' => PaymentTypeTenant::class,
            'printer_user' => PrinterUser::class,
            'product_configuration_rule_item' => ProductConfigurationRuleItem::class,
            'product_cross_selling_product' => ProductCrossSellingProduct::class,
            'product_product_configuration_group' => ProductProductConfigurationGroup::class,
            'product_product_option' => ProductProductOption::class,
            'product_product_property' => ProductProductProperty::class,
            'product_supplier' => ProductSupplier::class,
            'product_tenant' => ProductTenant::class,
            'queue_monitorable' => QueueMonitorable::class,
            'target_user' => TargetUser::class,
            'task_user' => TaskUser::class,
            'tenant_user' => TenantUser::class,
            'ticket_user' => TicketUser::class,
        ]);
    }
}
