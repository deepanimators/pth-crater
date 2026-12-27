<?php

/*
| Server-side strings for the store apps (push text, account-deletion e-mail, API messages). The backend ships English only, like the
| rest of resources/lang; the apps translate the machine-readable `error` codes themselves (docs/mobile/08-backend-delivered.md).
*/
return [
    'push' => [
        'approval_requested' => [
            'title' => 'Approval needed',
            'body' => ':summary is waiting for your decision.',
        ],
        'invoice_paid' => [
            'title' => 'Invoice paid',
            'body' => 'Payment of :amount received for invoice :number.',
        ],
        'payment_failed' => [
            'title' => 'Payment failed',
            'body' => 'A payment attempt of :amount for invoice :number failed.',
        ],
    ],

    'account_deletion' => [
        'requested_subject' => 'Your TUC Book account will be deleted on :date',
        'requested_body' => "We received a request to delete your TUC Book account.\nYour account and personal data will be erased on :date. Until then you can sign in and cancel the request from the app (Settings, Delete account).\nInvoices, payments and other accounting records your company must keep by law stay, without your personal details.\nIf you did not ask for this, sign in and cancel the request now and change your password.",
        'cancelled_subject' => 'Your TUC Book account deletion was cancelled',
        'cancelled_body' => 'The request to delete your TUC Book account was cancelled. Your account stays as it is.',
        'completed_subject' => 'Your TUC Book account was deleted',
        'completed_body' => 'Your TUC Book account and personal data were erased. Records your company must keep by law remain without your personal details.',
        'blocked' => 'You own a company. Transfer its ownership to another user or delete the company, then request deletion again.',
        'blocked_support' => 'You are the only member of your only company. Contact support to close it, then request deletion again.',
    ],
];
