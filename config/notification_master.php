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

        'payment_received' => [
            'title'      => 'Payment received',
            'message'    => '₹{amount} received from {customer} (Ref {ref}). ', //You get ₹{net_amount} after commission and discounts.
            'action_url' => '/store-panel/',
        ],

        'cashback_pending' => [
            'title'      => 'Cashback pending',
            'message'    => '₹{cashback} cashback for {customer} (Ref {ref}) is pending approval.',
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
    'support_new_message'         => ['title' => 'New message on {ticket_no}',  'message' => '{subject}'],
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
    ],
];