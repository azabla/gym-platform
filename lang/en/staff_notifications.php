<?php

/*
| Messages to staff, in the staff panel's inbox and the API's (ADR 0027).
| They don't show on a lock screen, so they name the member. Each staff
| member reads them in their own message language; Amharic is in
| lang/am/staff_notifications.php with the same keys (ADR 0034).
*/

return [

    'staff_online_payment' => [
        'title' => 'Paid online',
        'body' => ':member paid :amount online for :plan (receipt :receipt).',
        'sms' => ':gym: :member paid :amount online for :plan (receipt :receipt).',
    ],

    'staff_refund_needed' => [
        'title' => 'Refund needed',
        'body' => 'Chapa took :amount from :member that isn\'t due. Refund it from the gym\'s Chapa dashboard.',
        'sms' => ':gym: refund needed. Chapa took :amount from :member that isn\'t due. Refund it from the gym\'s Chapa dashboard.',
    ],

    'staff_member_froze' => [
        'title' => 'Frozen in the app',
        'body' => ':member froze their :plan membership in the app from :starts_on to :ends_on. It now ends on :membership_ends_on.',
        'sms' => ':gym: :member froze :plan in the app from :starts_on to :ends_on. It now ends on :membership_ends_on.',
    ],

    'staff_member_ended_freeze' => [
        'title' => 'Back early',
        'body' => ':member ended their freeze of :plan early in the app. It now ends on :membership_ends_on.',
        'sms' => ':gym: :member ended their freeze of :plan early. It now ends on :membership_ends_on.',
    ],

    'staff_members_to_call' => [
        'title' => 'Members to call',
        'body' => '{1} 1 member to call: a membership ends in the next 7 days with nothing sold after it.|[2,*] :count members to call: memberships ending in the next 7 days with nothing sold after them.',
        'sms' => '{1} :gym: 1 member to call today, a membership ending within 7 days.|[2,*] :gym: :count members to call today, memberships ending within 7 days.',
    ],

    // The platform's bill to the gym, for its owners only (ADR 0045).

    'staff_bill_issued' => [
        'title' => 'New platform invoice',
        'body' => 'Invoice :invoice for :amount, for :starts_on to :ends_on, is due on :due_on. If it isn\'t paid by :pauses_on, the gym is paused. See Platform bill for how to pay.',
        'sms' => ':gym: platform invoice :invoice for :amount is due on :due_on. Unpaid by :pauses_on, the gym is paused. Pay with :invoice as the reason.',
    ],

    'staff_bill_due_today' => [
        'title' => 'Platform invoice due today',
        'body' => 'Invoice :invoice is due today: :amount still to pay. If it isn\'t paid by :pauses_on, the gym is paused.',
        'sms' => ':gym: platform invoice :invoice is due today, :amount to pay. Unpaid by :pauses_on, the gym is paused.',
    ],

    'staff_bill_overdue' => [
        'title' => 'Platform invoice overdue',
        'body' => 'Invoice :invoice was due on :due_on: :amount still to pay. If it isn\'t paid by :pauses_on, the gym is paused.',
        'sms' => ':gym: platform invoice :invoice is overdue, :amount to pay. Unpaid by :pauses_on, the gym is paused.',
    ],

    'staff_bill_pauses_tomorrow' => [
        'title' => 'The gym pauses tomorrow',
        'body' => 'Invoice :invoice is still unpaid: :amount. Tomorrow the gym is paused: staff can\'t sign in, the door and the members\' app stop. Pay today to keep it open.',
        'sms' => ':gym: platform invoice :invoice is unpaid, :amount. The gym is paused tomorrow unless it is paid today.',
    ],

    'staff_bill_paused' => [
        'title' => 'Gym paused for an unpaid invoice',
        'body' => 'Invoice :invoice wasn\'t paid, so the gym is paused: staff can\'t sign in, the door and the members\' app are stopped. Nothing is deleted. Pay :amount and it reopens by itself.',
        'sms' => ':gym is paused: platform invoice :invoice is unpaid. Pay :amount with :invoice as the reason and it reopens by itself.',
    ],

    'staff_bill_paid' => [
        'title' => 'Platform invoice paid',
        'body' => 'Thank you: invoice :invoice for :amount is paid.',
        'sms' => ':gym: thank you, platform invoice :invoice for :amount is paid.',
    ],

    'staff_bill_paid_reopened' => [
        'title' => 'Paid: the gym is open again',
        'body' => 'Thank you: invoice :invoice for :amount is paid, and the gym is open again. Staff can sign in, and the door and the members\' app work.',
        'sms' => ':gym: thank you, platform invoice :invoice is paid. The gym is open again.',
    ],

    // The gym's platform plan, for its owners only (ADR 0081). The parts are
    // put together into :changes, only those that apply.

    'plan_parts' => [
        'opens' => 'New now: :features.',
        'ends' => 'Until :ends_on only: :features.',
        'ends_at_once' => 'No longer included: :features.',
        'lacks' => 'After that you no longer have: :features.',
        'over' => ':what: it allows :most, you have :now.',
    ],

    'staff_plan_changed' => [
        'title' => 'Your platform plan is now :plan',
        'body' => 'The gym is on the :plan plan. :changes The price applies from your next invoice. Nothing you recorded is deleted. See Platform plan.',
        'sms' => ':gym: your platform plan is now :plan. :changes',
    ],

    'staff_plan_changed_same_features' => [
        'title' => 'Your platform plan is now :plan',
        'body' => 'The gym is on the :plan plan, with the same features as before. The price applies from your next invoice. See Platform plan.',
        'sms' => ':gym: your platform plan is now :plan, with the same features. The price applies from your next invoice.',
    ],

    'staff_plan_declined' => [
        'title' => 'Your request for :plan wasn\'t accepted',
        'body' => 'The platform didn\'t accept your request for the :plan plan. Your plan stays as it is, and you can ask again in Platform plan. Why: :reason',
        'sms' => ':gym: your request for the :plan plan wasn\'t accepted. Why: :reason',
    ],

    'staff_trial_ending' => [
        'title' => 'Your free trial ends on :ends_on',
        'body' => 'The free trial has everything and ends on :ends_on. Then the gym is on the :plan plan. :changes To keep more, ask for a bigger plan in Platform plan.',
        'sms' => ':gym: the free trial ends on :ends_on, then you are on :plan. :changes Ask for a bigger plan in the staff panel.',
    ],

    // Something the platform gave on top of the plan (ADR 0083).
    'extra_parts' => [
        'until' => 'Until :ends_on.',
        'no_end' => 'It has no end date.',
        'free' => 'It is free.',
        'price' => ':amount a month, from your next invoice.',
    ],

    'staff_extra_given' => [
        'title' => 'Added to your platform plan: :extra',
        'body' => 'The platform added this on top of your plan: :extra. :terms You can use it now. See Platform plan.',
        'sms' => ':gym: the platform added :extra on top of your plan. :terms',
    ],

    'staff_extra_ending' => [
        'title' => 'An extra ends on :ends_on',
        'body' => 'What the platform added on top of your plan ends on :ends_on: :extra. Nothing you recorded is deleted. To keep it, ask for a bigger plan in Platform plan or call the platform.',
        'sms' => ':gym: :extra, added on top of your plan, ends on :ends_on. To keep it, ask for a bigger plan in the staff panel or call us.',
    ],

    'staff_extra_ended' => [
        'title' => 'An extra has ended',
        'body' => 'The platform ended what it had added on top of your plan: :extra. Nothing you recorded is deleted, and what is open can still be finished. See Platform plan.',
        'sms' => ':gym: the platform ended what it had added on top of your plan: :extra. Nothing you recorded is deleted.',
    ],

    // The SMS a gym may send in a month (ADR 0084).
    'staff_sms_nearly_out' => [
        'title' => 'Most of your SMS for :pay_month are used',
        'body' => 'Your gym has sent more than 80% of the :most SMS your platform plan allows a month. Once they are used, reminders and receipts go only to the app until :starts_on. Ask for a bigger plan on Platform plan.',
        'sms' => ':gym: more than 80% of your :most SMS for :pay_month are used.',
    ],

    'staff_sms_out' => [
        'title' => 'Your SMS for :pay_month are used up',
        'body' => 'Your gym has used the :most SMS your platform plan allows a month. Until :starts_on, reminders and receipts go only to the app; sign-in codes and payment links still go by SMS. Ask for a bigger plan on Platform plan.',
        'sms' => ':gym: your :most SMS for :pay_month are used up.',
    ],

    'staff_gym_closed' => [
        'title' => 'The gym is closed on the platform',
        'body' => 'The gym is closed on the platform. Sign in to the staff panel to download its members, memberships, payments and expenses before :erase_on, when they are erased.',
        'sms' => ':gym is closed on the platform. Owners: download your data from the staff panel before :erase_on, when it is erased.',
    ],

    'staff_gym_erased_soon' => [
        'title' => 'The gym\'s data is erased in a week',
        'body' => 'On :erase_on the closed gym\'s members, staff and their details are erased. Sign in to the staff panel to download its data before then.',
        'sms' => ':gym: its data is erased on :erase_on. Owners: download it from the staff panel before then.',
    ],

    'staff_turned_away' => [
        'title' => 'Turned away at the door',
        'body' => ':member was turned away at :branch: :reason.',
        'sms' => ':gym: :member was turned away at :branch: :reason.',
    ],

    // Personal training (ADR 0052): to the member's trainer.
    'staff_session_asked' => [
        'title' => 'Session asked for',
        'body' => ':member asked for a session on :session_on at :at. Confirm or decline it in Sessions.',
        'sms' => ':gym: :member asked for a session on :session_on at :at. Confirm or decline it in the staff app.',
    ],

    'staff_new_client' => [
        'title' => 'New client',
        'body' => ':member bought :package with you in the app, from :starts_on.',
        'sms' => ':gym: :member bought :package with you in the app, from :starts_on.',
    ],

    'staff_session_cancelled' => [
        'title' => 'Session cancelled by the member',
        'body' => ':member cancelled their session on :session_on at :at.',
        'sms' => ':gym: :member cancelled their session on :session_on at :at.',
    ],

    'staff_support_visit' => [
        'title' => 'Platform support opened your panel',
        'body' => ':admin from the platform opened your gym\'s staff panel to help, read-only, until :until. Why: :reason',
        'sms' => ':gym: platform support (:admin) opened your staff panel read-only until :until. Why: :reason',
    ],

    // Group classes (ADR 0056): to owners and managers of the branch.
    'staff_classes_need_a_trainer' => [
        'title' => 'Classes need a trainer',
        'body' => '{1} :trainer is off, so :class at :branch on :session_on at :at has no trainer. Put someone else on in Classes.|[2,*] :trainer is off, so :count classes at :branch have no trainer, the first :class on :session_on at :at. Put someone else on in Classes.',
        'sms' => '{1} :gym: :trainer is off, so :class at :branch on :session_on at :at has no trainer.|[2,*] :gym: :trainer is off, so :count classes at :branch have no trainer, the first on :session_on at :at.',
    ],

    // Cash handed over from a drawer (ADR 0070): to who received it.
    'staff_cash_handed_over' => [
        'title' => 'Cash handed to you: :amount',
        'body' => ':from handed you :amount at :branch. Confirm you got it under Money > Handovers.',
        'sms' => ':gym: :from handed you :amount at :branch. Confirm it in the panel.',
    ],

    // Online sign-ups (ADR 0075): to the desk of the branch they want. No name, as leads are erased.
    'staff_new_lead' => [
        'title' => 'New online sign-up',
        'body' => 'Someone signed up online for :place. Open the lead to call them.',
        'sms' => ':gym: someone signed up online for :place. Open Leads in the panel to call them.',
    ],

    // Shifts (ADR 0079): to the person, when someone else changed theirs.
    'staff_week_changed' => [
        'title' => 'Your weekly shifts changed',
        'body' => '{0} :by changed your weekly shifts. You have none in the next four weeks.|{1} :by changed your weekly shifts. The next one is on :session_on, :from to :until at :branch.',
        'sms' => '{0} :gym: :by changed your weekly shifts. You have none in the next four weeks.|{1} :gym: :by changed your weekly shifts. The next one is on :session_on, :from to :until at :branch.',
    ],

    'staff_day_changed' => [
        'title' => 'Your shift changed',
        'body' => '{0} :by changed your day on :starts_on. You aren\'t working.|{1} :by changed your day on :starts_on. You work :from to :until at :branch.|[2,*] :by changed your day on :starts_on. You have :count shifts, the first :from to :until at :branch.',
        'sms' => '{0} :gym: :by changed your day on :starts_on. You aren\'t working.|{1} :gym: :by changed your day on :starts_on. You work :from to :until at :branch.|[2,*] :gym: :by changed your day on :starts_on. You have :count shifts, the first :from to :until at :branch.',
    ],

    'staff_days_changed' => [
        'title' => 'Your shifts changed',
        'body' => '{0} :by changed your shifts from :starts_on to :ends_on. You aren\'t working on those days.|{1} :by changed your shifts from :starts_on to :ends_on. You have 1 shift on those days.|[2,*] :by changed your shifts from :starts_on to :ends_on. You have :count shifts on those days.',
        'sms' => '{0} :gym: :by changed your shifts from :starts_on to :ends_on. You aren\'t working on those days.|{1} :gym: :by changed your shifts from :starts_on to :ends_on. You have 1 shift on those days.|[2,*] :gym: :by changed your shifts from :starts_on to :ends_on. You have :count shifts on those days.',
    ],

    // Asking for time off (ADR 0085): in the inbox and by push only, so no SMS. Never the kind.
    'staff_time_off_asked' => [
        'title' => 'Time off asked for',
        'body' => '{1} :name asks for time off on :starts_on.|[2,*] :name asks for time off from :starts_on to :ends_on.',
    ],

    'staff_time_off_approved' => [
        'title' => 'Time off approved',
        'body' => '{1} :by approved your time off on :starts_on.|[2,*] :by approved your time off from :starts_on to :ends_on.',
    ],

    'staff_time_off_refused' => [
        'title' => 'Time off refused',
        'body' => '{1} :by refused your time off on :starts_on. Your shifts stay as they are.|[2,*] :by refused your time off from :starts_on to :ends_on. Your shifts stay as they are.',
    ],

    // Swapping shifts (ADR 0085): in the inbox and by push only, so no SMS.
    'one_shift' => ':starts_on, :from–:until at :branch',

    'staff_swap_asked' => [
        'title' => 'Take a shift?',
        'body' => ':name asks you to take their shift: :shift.',
    ],

    'staff_exchange_asked' => [
        'title' => 'Exchange shifts?',
        'body' => ':name asks to exchange shifts: you work :shift, and they work :back.',
    ],

    'staff_shift_offered' => [
        'title' => 'A shift to take',
        'body' => ':name offers :shift. The first to agree gets it, once an owner or manager approves.',
    ],

    'staff_swap_accepted' => [
        'title' => ':colleague agreed',
        'body' => ':colleague agreed to swap :shift with you. It waits for an owner or manager now.',
    ],

    'staff_swap_declined' => [
        'title' => ':colleague can\'t swap',
        'body' => ':colleague can\'t swap :shift with you. Your shifts stay as they are.',
    ],

    'staff_swap_withdrawn' => [
        'title' => 'Swap taken back',
        'body' => ':name took back the swap of :shift. Your shifts stay as they are.',
    ],

    'staff_swap_to_approve' => [
        'title' => 'A swap to approve',
        'body' => ':name and :colleague agreed to swap :shift. It waits for your approval.',
    ],

    'staff_swap_approved' => [
        'title' => 'Swap approved',
        'body' => ':by approved the swap. :colleague works :shift instead of :name.',
    ],

    'staff_exchange_approved' => [
        'title' => 'Swap approved',
        'body' => ':by approved the swap. :colleague works :shift, and :name works :back.',
    ],

    'staff_swap_refused' => [
        'title' => 'Swap refused',
        'body' => ':by refused the swap of :shift. Your shifts stay as they are.',
    ],

    // To owners and managers of the branch, once a shift.
    'staff_late' => [
        'title' => ':name is late',
        'body' => ':name hasn\'t clocked in at :branch. The shift started at :from.',
        'sms' => ':gym: :name hasn\'t clocked in at :branch. The shift started at :from.',
    ],

    // Staff pay (ADR 0080). Never how much: a push can show on a locked phone.
    'staff_pay_to_approve' => [
        'title' => 'Staff pay to approve',
        'body' => ':by sent staff pay for :pay_month for you to approve.',
        'sms' => ':gym: :by sent staff pay for :pay_month for you to approve. Open Staff pay in the panel.',
    ],

    'staff_paid' => [
        'title' => 'Your pay for :pay_month',
        'body' => '{0} Your payslip for :pay_month is ready, under My pay.|{1} You were paid for :pay_month. Your payslip is under My pay.',
        'sms' => '{0} :gym: your payslip for :pay_month is ready. Open My pay in the panel.|{1} :gym: you were paid for :pay_month. Your payslip is under My pay in the panel.',
    ],

    'staff_payment_undone' => [
        'title' => 'Your pay for :pay_month',
        'body' => 'Your pay for :pay_month was marked paid by mistake. It still waits to be paid, and you will be told when it is.',
        'sms' => ':gym: your pay for :pay_month was marked paid by mistake. It still waits to be paid, and we will tell you when it is.',
    ],

    'staff_advance_given' => [
        'title' => 'Salary advance',
        'body' => 'You were given an advance on your salary. It comes off your pay from :pay_month.',
        'sms' => ':gym: you were given an advance on your salary. It comes off your pay from :pay_month.',
    ],

    // The bank account pay goes to (ADR 0086): in the inbox and by push only, so no SMS.
    'staff_pay_account_to_confirm' => [
        'title' => 'Bank account to confirm',
        'body' => ':name\'s bank account ending :last_four waits for you to confirm it, before pay goes to it.',
    ],

    'staff_pay_account_entered' => [
        'title' => 'Your bank account for pay',
        'body' => ':by entered an account ending :last_four for your pay. An owner has to confirm it. If it isn\'t yours, tell them.',
    ],

    'staff_pay_account_set' => [
        'title' => 'Your bank account for pay',
        'body' => ':by changed the account your pay goes to: it ends :last_four. If it isn\'t yours, tell them.',
    ],

    'staff_pay_account_confirmed' => [
        'title' => 'Bank account confirmed',
        'body' => ':by confirmed your account ending :last_four. Your pay goes to it from now on.',
    ],

    'staff_pay_account_refused' => [
        'title' => 'Bank account refused',
        'body' => ':by refused your account ending :last_four. See why under My pay, and enter it again.',
    ],

    'staff_pay_account_removed' => [
        'title' => 'Bank account removed',
        'body' => ':by removed your account ending :last_four. Enter another one under My pay.',
    ],

    // Repeats whose audience was archived (ADR 0066): to who made them.
    'staff_repeat_stopped' => [
        'title' => 'Repeat stopped: :name',
        'body' => ':name stopped repeating because its audience, :audience, was archived. Start it again with another audience.',
        'sms' => ':gym: :name stopped repeating: its audience :audience was archived.',
    ],

    // Offers for an audience past 500 members (ADR 0065): to who scheduled it.
    'staff_offer_not_given' => [
        'title' => 'Offer not given: :offer',
        'body' => ':offer wasn\'t given: :audience holds :count members now, and an offer goes to at most 500. Narrow the audience and schedule it again.',
        'sms' => ':gym: :offer wasn\'t given: :audience holds :count members, more than 500.',
    ],

    // Scheduled offers (ADR 0064): to the staff member who scheduled it.
    'staff_offer_given' => [
        'title' => 'Offer given: :offer',
        'body' => '{0} :offer was due, but no member could get a code (:skipped skipped).|{1} :offer was given: 1 member got their own code, :skipped skipped.|[2,*] :offer was given: :count members got their own code, :skipped skipped.',
        'sms' => '{0} :gym: :offer was due, but no member could get a code.|{1} :gym: :offer was given to 1 member.|[2,*] :gym: :offer was given to :count members.',
    ],

];
