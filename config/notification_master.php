<?php

/*
 * config/notification_master.php
 *
 * One entry per notification type. Placeholders like {amount} are filled from the
 * payload passed to NotifyMasterBellIcon::send(). To add a notification: add an entry
 * here, then call send() where the event happens.
 */
return [

    // Read notifications older than this are deleted by NotifyMasterBellIcon::prune()
    'retention_days' => 90,

    // Payload keys formatted as money (1,234.50) when rendered into title / message
    'money_keys' => ['amount', 'net_amount', 'cashback'],

    'types' => [

        'mobile_recharge_success' => [
            'title' => 'Recharge successful',
            'message' => 'Your ₹{amount} mobile recharge was successful. Reference {ref}.',
            'action_url' => '/web/prepaid',
        ],

        'payment_received' => [
            'title'      => 'Payment received',
            'message'    => '₹{amount} received from {customer} (Ref {ref}). ', //You get ₹{net_amount} after commission and discounts.
            'action_url' => '/store-panel/',
        ],

        // to the customer, when their payment to a store went through
        'payment_success' => [
            'title'      => 'Payment successful',
            'message'    => '₹{amount} paid to {store} (Ref {ref}).',
        ],

        // admin panel -> stores ("Send notification")
        'admin_announcement' => [
            'title'   => '{title}',
            'message' => '{message}',
        ],

        'cashback_pending' => [
            'title'      => 'Cashback pending',
            'message'    => 'Cashback for {customer} (Ref {ref}) is pending approval.',
            'action_url' => '/store-panel/reward-pending-ledger',
        ],

        'cashback_released' => [
            'title'      => 'Cashback released',
            'message'    => '₹{cashback} cashback for {customer} (Ref {ref}) has been released.',
            'action_url' => '/store-panel/reward-pending-ledger',
        ],

        'cashback_rejected' => [
            'title'      => 'Cashback rejected',
            'message'    => '₹{cashback} cashback for {customer} (Ref {ref}) was rejected. {remarks}',
            'action_url' => '/store-panel/reward-pending-ledger',
        ],

    'support_ticket_created'      => ['title' => 'Ticket raised',               'message' => '{ticket_no}: {subject}'],
    'support_ticket_assigned'     => ['title' => 'Ticket assigned',             'message' => '{ticket_no}: {subject}'],
    'support_ticket_unassigned'   => ['title' => 'Ticket needs an owner',       'message' => '{ticket_no} has no available staff: {subject}'],
    'support_new_message'         => ['title' => '{sender} · {ticket_no}',      'message' => '{preview}'],
    'support_status_changed'      => ['title' => 'Ticket status updated',       'message' => '{ticket_no} is now {status_label}'],
    'support_info_requested'      => ['title' => 'More information needed',     'message' => '{ticket_no}: please check the latest message'],
    'support_resolution_proposed' => ['title' => 'Resolution needs approval',   'message' => '{ticket_no}: {subject}'],
    'support_resolution_rejected' => ['title' => 'Resolution sent back',        'message' => '{ticket_no}: admin asked for changes'],
    'support_resolved'            => ['title' => 'Ticket resolved',             'message' => '{ticket_no}: {subject}'],
    'support_closed'              => ['title' => 'Ticket closed',               'message' => '{ticket_no}: {subject}'],
    'support_reopened'            => ['title' => 'Ticket reopened',             'message' => '{ticket_no}: {subject}'],
    'support_escalated'           => ['title' => 'Ticket escalated to admin',   'message' => '{ticket_no}: {subject}'],
    'support_sla_warning'         => ['title' => 'SLA deadline approaching',    'message' => '{ticket_no} is due soon'],
    'support_sla_breached'        => ['title' => 'SLA breached',                'message' => '{ticket_no} has passed its deadline'],
     'scratch_card_available' => [
        'title'      => 'You have a scratch card',
        'message'    => 'Your cashback for ref {ref} is ready. Scratch it before {expires_on}.',
        'action_url' => '/web/scratch-cards?card_id={card_id}',
    ],
    'scratch_card_expiring' => [
        'title'      => 'Scratch card expiring soon',
        'message'    => 'Your scratch card for ref {ref} expires on {expires_on}. Scratch it now.',
        'action_url' => '/web/scratch-cards?card_id={card_id}',
    ],
    'scratch_card_credited' => [
        'title'      => 'Cashback credited',
        'message'    => '{amount} GoerCoin from your scratch card (ref {ref}) was added to your wallet.',
        'action_url' => '/web/scratch-cards?card_id={card_id}',
    ],
    'scratch_card_expired' => [
        'title'      => 'Scratch card expired',
        'message'    => 'Your scratch card for ref {ref} expired before it was scratched.',
        'action_url' => '/web/scratch-cards?card_id={card_id}',
    ],
    ],
];
