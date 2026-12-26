<?php

use Crater\Models\Customer;
use Crater\Models\CustomField;
use Crater\Models\Estimate;
use Crater\Models\ExchangeRateProvider;
use Crater\Models\Expense;
use Crater\Models\Invoice;
use Crater\Models\Item;
use Crater\Models\Note;
use Crater\Models\Payment;
use Crater\Models\RecurringInvoice;
use Crater\Models\TaxType;

return [
    'abilities' => [

        // Customer
        [
            "name" => "view customer",
            "ability" => "view-customer",
            "model" => Customer::class,
        ],
        [
            "name" => "create customer",
            "ability" => "create-customer",
            "model" => Customer::class,
            "depends_on" => [
                'view-customer',
                'view-custom-field',
            ]
        ],
        [
            "name" => "edit customer",
            "ability" => "edit-customer",
            "model" => Customer::class,
            "depends_on" => [
                'view-customer',
                'view-custom-field',
            ]
        ],
        [
            "name" => "delete customer",
            "ability" => "delete-customer",
            "model" => Customer::class,
            "depends_on" => [
                'view-customer',
            ]
        ],

        // Item
        [
            "name" => "view item",
            "ability" => "view-item",
            "model" => Item::class,
        ],
        [
            "name" => "create item",
            "ability" => "create-item",
            "model" => Item::class,
            "depends_on" => [
                'view-item',
                'view-tax-type'
            ]
        ],
        [
            "name" => "edit item",
            "ability" => "edit-item",
            "model" => Item::class,
            "depends_on" => [
                'view-item',
            ]
        ],
        [
            "name" => "delete item",
            "ability" => "delete-item",
            "model" => Item::class,
            "depends_on" => [
                'view-item',
            ]
        ],

        // Tax Type
        [
            "name" => "view tax type",
            "ability" => "view-tax-type",
            "model" => TaxType::class,
        ],
        [
            "name" => "create tax type",
            "ability" => "create-tax-type",
            "model" => TaxType::class,
            "depends_on" => [
                'view-tax-type',
            ]
        ],
        [
            "name" => "edit tax type",
            "ability" => "edit-tax-type",
            "model" => TaxType::class,
            "depends_on" => [
                'view-tax-type',
            ]
        ],
        [
            "name" => "delete tax type",
            "ability" => "delete-tax-type",
            "model" => TaxType::class,
            "depends_on" => [
                'view-tax-type',
            ]
        ],

        // Estimate
        [
            "name" => "view estimate",
            "ability" => "view-estimate",
            "model" => Estimate::class,
        ],
        [
            "name" => "create estimate",
            "ability" => "create-estimate",
            "model" => Estimate::class,
            "depends_on" => [
                'view-estimate',
                'view-item',
                'view-tax-type',
                'view-customer',
                'view-custom-field',
                'view-all-notes'
            ]
        ],
        [
            "name" => "edit estimate",
            "ability" => "edit-estimate",
            "model" => Estimate::class,
            "depends_on" => [
                'view-item',
                'view-estimate',
                'view-tax-type',
                'view-customer',
                'view-custom-field',
                'view-all-notes'
            ]
        ],
        [
            "name" => "delete estimate",
            "ability" => "delete-estimate",
            "model" => Estimate::class,
            "depends_on" => [
                'view-estimate',
            ]
        ],
        [
            "name" => "send estimate",
            "ability" => "send-estimate",
            "model" => Estimate::class,
        ],

        // Invoice
        [
            "name" => "view invoice",
            "ability" => "view-invoice",
            "model" => Invoice::class,
        ],
        [
            "name" => "create invoice",
            "ability" => "create-invoice",
            "model" => Invoice::class,
            'owner_only' => false,
            "depends_on" => [
                'view-item',
                'view-invoice',
                'view-tax-type',
                'view-customer',
                'view-custom-field',
                'view-all-notes'
            ]
        ],
        [
            "name" => "edit invoice",
            "ability" => "edit-invoice",
            "model" => Invoice::class,
            "depends_on" => [
                'view-item',
                'view-invoice',
                'view-tax-type',
                'view-customer',
                'view-custom-field',
                'view-all-notes'
            ]
        ],
        [
            "name" => "delete invoice",
            "ability" => "delete-invoice",
            "model" => Invoice::class,
            "depends_on" => [
                'view-invoice'
            ]
        ],
        [
            "name" => "send invoice",
            "ability" => "send-invoice",
            "model" => Invoice::class,
        ],

        // Recurring Invoice
        [
            "name" => "view recurring invoice",
            "ability" => "view-recurring-invoice",
            "model" => RecurringInvoice::class,
        ],
        [
            "name" => "create recurring invoice",
            "ability" => "create-recurring-invoice",
            "model" => RecurringInvoice::class,
            "depends_on" => [
                'view-item',
                'view-recurring-invoice',
                'view-tax-type',
                'view-customer',
                'view-all-notes',
                'send-invoice'
            ]
        ],
        [
            "name" => "edit recurring invoice",
            "ability" => "edit-recurring-invoice",
            "model" => RecurringInvoice::class,
            "depends_on" => [
                'view-item',
                'view-recurring-invoice',
                'view-tax-type',
                'view-customer',
                'view-all-notes',
                'send-invoice'
            ]
        ],
        [
            "name" => "delete recurring invoice",
            "ability" => "delete-recurring-invoice",
            "model" => RecurringInvoice::class,
            "depends_on" => [
                'view-recurring-invoice',
            ]
        ],

        // Payment
        [
            "name" => "view payment",
            "ability" => "view-payment",
            "model" => Payment::class,
        ],
        [
            "name" => "create payment",
            "ability" => "create-payment",
            "model" => Payment::class,
            "depends_on" => [
                'view-customer',
                'view-payment',
                'view-invoice',
                'view-custom-field',
                'view-all-notes'
            ]
        ],
        [
            "name" => "edit payment",
            "ability" => "edit-payment",
            "model" => Payment::class,
            "depends_on" => [
                'view-customer',
                'view-payment',
                'view-invoice',
                'view-custom-field',
                'view-all-notes'
            ]
        ],
        [
            "name" => "delete payment",
            "ability" => "delete-payment",
            "model" => Payment::class,
            "depends_on" => [
                'view-payment',
            ]
        ],
        [
            "name" => "send payment",
            "ability" => "send-payment",
            "model" => Payment::class,
        ],

        // Expense
        [
            "name" => "view expense",
            "ability" => "view-expense",
            "model" => Expense::class,
        ],
        [
            "name" => "create expense",
            "ability" => "create-expense",
            "model" => Expense::class,
            "depends_on" => [
                'view-customer',
                'view-expense',
                'view-custom-field',
            ]
        ],
        [
            "name" => "edit expense",
            "ability" => "edit-expense",
            "model" => Expense::class,
            "depends_on" => [
                'view-customer',
                'view-expense',
                'view-custom-field',
            ]
        ],
        [
            "name" => "delete expense",
            "ability" => "delete-expense",
            "model" => Expense::class,
            "depends_on" => [
                'view-expense',
            ]
        ],

        // Custom Field
        [
            "name" => "view custom field",
            "ability" => "view-custom-field",
            "model" => CustomField::class,
        ],
        [
            "name" => "create custom field",
            "ability" => "create-custom-field",
            "model" => CustomField::class,
            "depends_on" => [
                'view-custom-field',
            ]
        ],
        [
            "name" => "edit custom field",
            "ability" => "edit-custom-field",
            "model" => CustomField::class,
            "depends_on" => [
                'view-custom-field',
            ]
        ],
        [
            "name" => "delete custom field",
            "ability" => "delete-custom-field",
            "model" => CustomField::class,
            "depends_on" => [
                'view-custom-field',
            ]
        ],

        // Financial Reports
        [
            "name" => "view financial reports",
            "ability" => "view-financial-reports",
            "model" => null,
        ],

        // Read-only access to the embedded ledger and the audit trail (Auditor role)
        [
            "name" => "view accounting",
            "ability" => "view-accounting",
            "model" => null,
        ],
        [
            "name" => "view audit log",
            "ability" => "view-audit-log",
            "model" => null,
        ],

        // Granular module abilities (config/rbac.php): <action>-<module>
        ["name" => "create accounting", "ability" => "create-accounting", "model" => null, "depends_on" => ['view-accounting']],
        ["name" => "edit accounting", "ability" => "edit-accounting", "model" => null, "depends_on" => ['view-accounting']],
        ["name" => "delete accounting", "ability" => "delete-accounting", "model" => null, "depends_on" => ['view-accounting']],
        ["name" => "approve accounting", "ability" => "approve-accounting", "model" => null, "depends_on" => ['view-accounting']],
        ["name" => "export accounting", "ability" => "export-accounting", "model" => null, "depends_on" => ['view-accounting']],
        ["name" => "view purchases", "ability" => "view-purchases", "model" => null],
        ["name" => "create purchases", "ability" => "create-purchases", "model" => null, "depends_on" => ['view-purchases']],
        ["name" => "edit purchases", "ability" => "edit-purchases", "model" => null, "depends_on" => ['view-purchases']],
        ["name" => "delete purchases", "ability" => "delete-purchases", "model" => null, "depends_on" => ['view-purchases']],
        ["name" => "approve purchases", "ability" => "approve-purchases", "model" => null, "depends_on" => ['view-purchases']],
        ["name" => "export purchases", "ability" => "export-purchases", "model" => null, "depends_on" => ['view-purchases']],
        ["name" => "view banking", "ability" => "view-banking", "model" => null],
        ["name" => "create banking", "ability" => "create-banking", "model" => null, "depends_on" => ['view-banking']],
        ["name" => "edit banking", "ability" => "edit-banking", "model" => null, "depends_on" => ['view-banking']],
        ["name" => "delete banking", "ability" => "delete-banking", "model" => null, "depends_on" => ['view-banking']],
        ["name" => "approve banking", "ability" => "approve-banking", "model" => null, "depends_on" => ['view-banking']],
        ["name" => "export banking", "ability" => "export-banking", "model" => null, "depends_on" => ['view-banking']],
        ["name" => "export audit log", "ability" => "export-audit-log", "model" => null, "depends_on" => ['view-audit-log']],
        ["name" => "view privacy", "ability" => "view-privacy", "model" => null],
        ["name" => "create privacy", "ability" => "create-privacy", "model" => null, "depends_on" => ['view-privacy']],
        ["name" => "edit privacy", "ability" => "edit-privacy", "model" => null, "depends_on" => ['view-privacy']],
        ["name" => "approve privacy", "ability" => "approve-privacy", "model" => null, "depends_on" => ['view-privacy']],
        ["name" => "export privacy", "ability" => "export-privacy", "model" => null, "depends_on" => ['view-privacy']],
        ["name" => "view inventory", "ability" => "view-inventory", "model" => null],
        ["name" => "create inventory", "ability" => "create-inventory", "model" => null, "depends_on" => ['view-inventory']],
        ["name" => "edit inventory", "ability" => "edit-inventory", "model" => null, "depends_on" => ['view-inventory']],
        ["name" => "approve inventory", "ability" => "approve-inventory", "model" => null, "depends_on" => ['view-inventory']],
        ["name" => "view ai assistant", "ability" => "view-ai-assistant", "model" => null],
        ["name" => "create ai assistant", "ability" => "create-ai-assistant", "model" => null, "depends_on" => ['view-ai-assistant']],
        ["name" => "view gst compliance", "ability" => "view-gst-compliance", "model" => null],
        ["name" => "create gst compliance", "ability" => "create-gst-compliance", "model" => null, "depends_on" => ['view-gst-compliance']],
        ["name" => "view approvals", "ability" => "view-approvals", "model" => null],
        ["name" => "create approvals", "ability" => "create-approvals", "model" => null, "depends_on" => ['view-approvals']],
        ["name" => "edit approvals", "ability" => "edit-approvals", "model" => null, "depends_on" => ['view-approvals']],
        ["name" => "delete approvals", "ability" => "delete-approvals", "model" => null, "depends_on" => ['view-approvals']],
        ["name" => "view tally import", "ability" => "view-tally-import", "model" => null],
        ["name" => "create tally import", "ability" => "create-tally-import", "model" => null, "depends_on" => ['view-tally-import']],
        ["name" => "edit tally import", "ability" => "edit-tally-import", "model" => null, "depends_on" => ['view-tally-import']],
        ["name" => "view payment links", "ability" => "view-payment-links", "model" => null],
        ["name" => "create payment links", "ability" => "create-payment-links", "model" => null, "depends_on" => ['view-payment-links']],
        ["name" => "edit payment links", "ability" => "edit-payment-links", "model" => null, "depends_on" => ['view-payment-links']],
        ["name" => "view public api", "ability" => "view-public-api", "model" => null],
        ["name" => "create public api", "ability" => "create-public-api", "model" => null, "depends_on" => ['view-public-api']],
        ["name" => "edit public api", "ability" => "edit-public-api", "model" => null, "depends_on" => ['view-public-api']],
        ["name" => "delete public api", "ability" => "delete-public-api", "model" => null, "depends_on" => ['view-public-api']],

        // Exchange Rate Provider
        [
            "name" => "view exchange rate provider",
            "ability" => "view-exchange-rate-provider",
            "model" => ExchangeRateProvider::class,
            'owner_only' => false,
        ],
        [
            "name" => "create exchange rate provider",
            "ability" => "create-exchange-rate-provider",
            "model" => ExchangeRateProvider::class,
            'owner_only' => false,
            "depends_on" => [
                'view-exchange-rate-provider',
            ]
        ],
        [
            "name" => "edit exchange rate provider",
            "ability" => "edit-exchange-rate-provider",
            "model" => ExchangeRateProvider::class,
            'owner_only' => false,
            "depends_on" => [
                'view-exchange-rate-provider',
            ]
        ],
        [
            "name" => "delete exchange rate provider",
            "ability" => "delete-exchange-rate-provider",
            "model" => ExchangeRateProvider::class,
            'owner_only' => false,
            "depends_on" => [
                'view-exchange-rate-provider',
            ]
        ],

        // Settings
        [
            "name" => "view company dashboard",
            "ability" => "dashboard",
            "model" => null,
        ],
        [
            "name" => "view all notes",
            "ability" => "view-all-notes",
            "model" => Note::class,
        ],
        [
            "name" => "manage notes",
            "ability" => "manage-all-notes",
            "model" => Note::class,
            "depends_on" => [
                'view-all-notes'
            ]
        ]
    ]
];
