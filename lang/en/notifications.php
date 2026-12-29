<?php

/*
| Messages to members (ADR 0012), in the inbox, by push and by SMS. They show
| on a lock screen, so they name the gym and the plan, never a person's name,
| phone number or payment reference. Amharic is in lang/am/notifications.php,
| with the same keys; a key missing there falls back to this file. SMS go in
| the member's message language, pushes and the inbox in the app's (ADR 0034).
*/

return [

    'membership_expiring' => [
        'title' => 'Membership ending soon',
        'body' => '{1} Your :plan membership at :gym ends tomorrow, :ends_on.|[2,*] Your :plan membership at :gym ends in :count days, on :ends_on.',
        'sms' => ':gym: your :plan membership ends on :ends_on. Renew at the desk to keep training.',
    ],

    // Texted at the desk's request only, so it has no inbox title or body (ADR 0031).
    'payment_link_sent' => [
        'sms' => ':gym: pay :amount for :plan here: :url',
    ],

    'lead_text' => [
        'sms' => ':gym: :text',
    ],

    'member_erasure_scheduled' => [
        'title' => 'Your details will be erased',
        'body' => 'As asked, :gym will erase your details on :erase_on. If this is a mistake, tell the gym before then.',
        'sms' => ':gym: as asked, your details will be erased on :erase_on. If this is a mistake, tell the gym before then.',
    ],

    'membership_expired' => [
        'title' => 'Membership ended',
        'body' => 'Your :plan membership at :gym ended on :ends_on. Renew it to keep training.',
        'sms' => ':gym: your :plan membership ended on :ends_on. Renew at the desk to keep training.',
    ],

    'membership_frozen' => [
        'title' => 'Membership frozen',
        'body' => 'Your :plan membership at :gym is frozen from :starts_on to :ends_on. It now ends on :membership_ends_on.',
    ],

    'membership_extended_for_pause' => [
        'title' => 'Membership extended',
        'body' => ':gym was paused, so your :plan membership gets those :days days back. It now ends on :membership_ends_on.',
    ],

    // The desk changed their plan partway through (ADR 0078); the count is booked classes the new plan doesn't include.
    'plan_changed' => [
        'title' => 'Your plan is now :plan',
        'body' => '{0} Your plan at :gym is now :plan, from :starts_on to :ends_on. Taken off its price for what you didn\'t use: :credit. Left to pay: :owed.|{1} Your plan at :gym is now :plan, from :starts_on to :ends_on. Taken off its price for what you didn\'t use: :credit. Left to pay: :owed. It doesn\'t include a class you had booked, so your place was cancelled.|[2,*] Your plan at :gym is now :plan, from :starts_on to :ends_on. Taken off its price for what you didn\'t use: :credit. Left to pay: :owed. It doesn\'t include :count classes you had booked, so your places were cancelled.',
        'sms' => '{0} :gym: your plan is now :plan, until :ends_on. Taken off for what you didn\'t use: :credit. Left to pay: :owed.|{1} :gym: your plan is now :plan, until :ends_on. Taken off for what you didn\'t use: :credit. Left to pay: :owed. It doesn\'t include 1 class you booked, so your place was cancelled.|[2,*] :gym: your plan is now :plan, until :ends_on. Taken off for what you didn\'t use: :credit. Left to pay: :owed. It doesn\'t include :count classes you booked, so your places were cancelled.',
    ],

    'plan_changed_with_refund' => [
        'title' => 'Your plan is now :plan',
        'body' => '{0} Your plan at :gym is now :plan, from :starts_on to :ends_on, paid with what you didn\'t use. The gym will give you back :refund.|{1} Your plan at :gym is now :plan, from :starts_on to :ends_on, paid with what you didn\'t use. The gym will give you back :refund. It doesn\'t include a class you had booked, so your place was cancelled.|[2,*] Your plan at :gym is now :plan, from :starts_on to :ends_on, paid with what you didn\'t use. The gym will give you back :refund. It doesn\'t include :count classes you had booked, so your places were cancelled.',
        'sms' => '{0} :gym: your plan is now :plan, until :ends_on, paid with what you didn\'t use. We will give you back :refund.|{1} :gym: your plan is now :plan, until :ends_on, paid with what you didn\'t use. We will give you back :refund. It doesn\'t include 1 class you booked, so your place was cancelled.|[2,*] :gym: your plan is now :plan, until :ends_on, paid with what you didn\'t use. We will give you back :refund. It doesn\'t include :count classes you booked, so your places were cancelled.',
    ],

    'payment_receipt' => [
        'title' => 'Receipt :receipt',
        'body' => 'Receipt :receipt: :amount for :plan at :gym. Still owed: :owed.',
        'sms' => ':gym receipt :receipt: :amount for :plan. Still owed: :owed. Thank you.',
    ],

    'payment_succeeded' => [
        'title' => 'Payment received',
        'body' => 'Your payment of :amount for :plan at :gym was recorded.',
    ],

    'visit_denied' => [
        'title' => 'Check-in refused',
        'body' => 'You couldn\'t check in at :branch: :reason',
    ],

    'visits_running_low' => [
        'title' => 'One visit left',
        'body' => 'You have one visit left on your :plan membership at :gym. Renew it to keep training.',
    ],

    // The member's home branch closes, or opens other hours, soon (ADR 0037).
    'branch_closed' => [
        'title' => ':branch closed',
        'body' => '{1} :branch at :gym is closed on :starts_on: :reason.|[2,*] :branch at :gym is closed from :starts_on to :ends_on: :reason.',
    ],

    'branch_hours_changed' => [
        'title' => ':branch opens other hours',
        'body' => '{1} :branch at :gym is open only :opens_at–:closes_at on :starts_on: :reason.|[2,*] :branch at :gym is open only :opens_at–:closes_at from :starts_on to :ends_on: :reason.',
    ],

    // A closure the member was told about was taken back (ADR 0039).
    'branch_reopened' => [
        'title' => ':branch open as usual',
        'body' => '{1} :branch at :gym is open as usual on :starts_on after all.|[2,*] :branch at :gym is open as usual from :starts_on to :ends_on after all.',
    ],

    // The gym's own words, the same in every language (ADR 0015).
    'announcement' => [
        'title' => ':title',
        'body' => ':body',
    ],

    // Why a check-in was refused, by Volt's reason code (ADR 0011).
    // Personal training (ADR 0052).
    'training_session_booked' => [
        'title' => 'Session booked',
        'body' => 'Your session with :trainer at :gym is booked for :session_on at :at.',
    ],

    'training_session_declined' => [
        'title' => 'Session not available',
        'body' => ':trainer at :gym can\'t take your session on :session_on at :at. Ask for another time in the app.',
    ],

    'training_session_cancelled' => [
        'title' => 'Session cancelled',
        'body' => 'Your session with :trainer at :gym on :session_on at :at is cancelled. It is back on your training to book again.',
    ],

    // Member progress (ADR 0074).
    'progress_goal_reached' => [
        'title' => 'Goal reached',
        'body' => 'You reached your goal of :target at :gym. Well done!',
    ],

    'training_session_reminder' => [
        'title' => 'Session at :at',
        'body' => 'Your session with :trainer at :gym starts at :at :when.',
    ],

    // The day of a reminder: today, or the date (ADR 0082).
    'when' => [
        'today' => 'today',
        'on_day' => 'on :session_on',
    ],

    // Group classes (ADR 0055).
    'class_place_given' => [
        'title' => 'You have a place in :class',
        'body' => 'A place freed up in :class at :branch, :gym, on :session_on at :at, and it is yours.',
    ],

    'class_cancelled' => [
        'title' => ':class cancelled',
        'body' => ':class at :branch, :gym, on :session_on at :at is cancelled: :reason',
    ],

    'class_changed' => [
        'title' => ':class changed',
        'body' => ':class at :branch, :gym, is now on :session_on at :at. Cancel your place in the app if this doesn\'t suit you.',
    ],

    'class_reminder' => [
        'title' => ':class at :at',
        'body' => 'Your class, :class at :branch, :gym, starts at :at :when.',
    ],

    // A promo code the gym gave the member alone (ADR 0061).
    'invoice_raised' => [
        'title' => 'Invoice :invoice: :total',
        'body' => ':gym sent you invoice :invoice for :total. Pay it at the desk or in the app.',
        'sms' => ':gym: invoice :invoice for :total. Pay it at the desk or in the app.',
    ],

    // Reminders about an invoice still owed on (ADR 0072): 3 days before it is due, on the day, and 3 days after.
    'invoice_due_soon' => [
        'title' => 'Invoice :invoice due soon',
        'body' => 'Invoice :invoice from :gym is due on :due_on. Still owed: :owed. Pay it at the desk or in the app.',
        'sms' => ':gym: invoice :invoice is due on :due_on. Still owed: :owed. Pay at the desk or in the app.',
    ],

    'invoice_due_today' => [
        'title' => 'Invoice :invoice due today',
        'body' => 'Invoice :invoice from :gym is due today. Still owed: :owed. Pay it at the desk or in the app.',
        'sms' => ':gym: invoice :invoice is due today. Still owed: :owed. Pay at the desk or in the app.',
    ],

    'invoice_overdue' => [
        'title' => 'Invoice :invoice overdue',
        'body' => 'Invoice :invoice from :gym was due on :due_on. Still owed: :owed. Pay it at the desk or in the app.',
        'sms' => ':gym: invoice :invoice was due on :due_on. Still owed: :owed. Pay at the desk or in the app.',
    ],

    // Paying in parts (ADR 0077): what was agreed, then 3 days before each part is due, on the day, and 3 days after.
    'parts_agreed' => [
        'title' => 'Paying for :for in parts',
        'body' => '{1} You agreed with :gym to pay the :total owed for :for by :due_on, at the desk or in the app.|[2,*] You agreed with :gym to pay :total for :for in :count parts. The first, :first, is due on :due_on. Pay at the desk or in the app.',
        'sms' => '{1} :gym: you agreed to pay the :total owed for :for by :due_on.|[2,*] :gym: you agreed to pay :total for :for in :count parts. The first, :first, is due on :due_on.',
    ],

    'part_due_soon' => [
        'title' => 'Payment for :for due soon',
        'body' => 'Your next part for :for at :gym is due on :due_on: :owed. Pay it at the desk or in the app.',
        'sms' => ':gym: your next part for :for, :owed, is due on :due_on. Pay at the desk or in the app.',
    ],

    'part_due_today' => [
        'title' => 'Payment for :for due today',
        'body' => 'Your part for :for at :gym is due today: :owed. Pay it at the desk or in the app.',
        'sms' => ':gym: your part for :for, :owed, is due today. Pay at the desk or in the app.',
    ],

    'part_late' => [
        'title' => 'Payment for :for is late',
        'body' => 'Your part for :for at :gym was due on :due_on. Still owed on it: :owed. Pay it at the desk or in the app.',
        'sms' => ':gym: your part for :for was due on :due_on. Still owed on it: :owed. Pay at the desk or in the app.',
    ],

    'promo_code_given' => [
        'title' => 'A promo code for you',
        'body' => ':gym gave you a promo code: :code takes :discount off. Use it in the app or at the desk by :ends_on.',
        'sms' => ':gym: your promo code :code takes :discount off. Use it by :ends_on.',
    ],

    // A friend the member sent joined, with the member's reward (ADR 0076). It doesn't name the friend.
    'referral_rewarded' => [
        'title' => 'Your friend joined: :discount off',
        'body' => 'A friend you invited joined :gym. Thank you! Your code :code takes :discount off. Use it in the app or at the desk by :ends_on.',
        'sms' => ':gym: a friend you invited joined. Thank you! Your code :code takes :discount off. Use it by :ends_on.',
    ],

    // A training pack or class pass running low, used up or ending (ADR 0059).
    'training_running_low' => [
        'title' => 'Training nearly used up',
        'body' => 'Your :package training at :gym is nearly used up. Buy more in the app to keep training.',
    ],

    'training_used_up' => [
        'title' => 'Training used up',
        'body' => 'You have used every session of your :package training at :gym. Buy more in the app to keep training.',
    ],

    'training_ending' => [
        'title' => 'Training ending soon',
        'body' => '{1} Your :package training at :gym ends tomorrow, :ends_on. Sessions left to book: :left.|[2,*] Your :package training at :gym ends in :count days, on :ends_on. Sessions left to book: :left.',
        'sms' => ':gym: your :package training ends on :ends_on. Sessions left to book: :left.',
    ],

    'class_pass_running_low' => [
        'title' => 'Class pass nearly used up',
        'body' => 'Your :pass class pass at :gym is nearly used up. Buy another in the app to keep coming to classes.',
    ],

    'class_pass_used_up' => [
        'title' => 'Class pass used up',
        'body' => 'You have used every class on your :pass class pass at :gym. Buy another in the app to keep coming to classes.',
    ],

    'class_pass_ending' => [
        'title' => 'Class pass ending soon',
        'body' => '{1} Your :pass class pass at :gym ends tomorrow, :ends_on. Classes left to book: :left.|[2,*] Your :pass class pass at :gym ends in :count days, on :ends_on. Classes left to book: :left.',
        'sms' => ':gym: your :pass class pass ends on :ends_on. Classes left to book: :left.',
    ],

    'reasons' => [
        'CREDENTIAL_INVALID' => 'the QR code wasn\'t recognised.',
        'CREDENTIAL_REVOKED' => 'this phone\'s QR code was replaced. Open the app to get a new one.',
        'CODE_EXPIRED' => 'the QR code had expired. Check your phone\'s clock.',
        'CODE_ALREADY_USED' => 'that QR code was already used.',
        'OUTSIDE_HOURS' => 'the branch is closed at this time.',
        'MEMBERSHIP_NONE' => 'you have no membership for today.',
        'MEMBERSHIP_EXPIRED' => 'your membership has ended.',
        'MEMBERSHIP_FROZEN' => 'your membership is frozen today.',
        'BRANCH_NOT_ALLOWED' => 'your membership isn\'t valid at this branch.',
        'VISITS_USED_UP' => 'you have used every visit of your membership, or kept the last ones for classes you booked.',
        'ALREADY_CHECKED_IN' => 'you checked in less than 5 minutes ago.',
    ],

];
