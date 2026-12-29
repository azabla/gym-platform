<?php

/*
| Amharic messages to members, with the same keys and placeholders as
| lang/en/notifications.php; a key missing here falls back to English. Like
| the English, they name the gym and the plan, never a person. Words follow
| docs/amharic-glossary.md; dates come written out, the Ethiopian date with
| the Gregorian beside it, or the Ethiopian date alone in an SMS (ADR 0034,
| ADR 0041). For a fluent speaker to review.
*/

return [

    'membership_expiring' => [
        'title' => 'አባልነትዎ በቅርቡ ያበቃል',
        'body' => '{1} በ:gym ያለዎት የ:plan አባልነት ነገ፣ :ends_on፣ ያበቃል።|[2,*] በ:gym ያለዎት የ:plan አባልነት በ:count ቀን ውስጥ፣ :ends_on፣ ያበቃል።',
        'sms' => ':gym፦ የ:plan አባልነትዎ :ends_on ያበቃል። ስፖርትዎን ለመቀጠል በመስተንግዶ ያድሱ።',
    ],

    'payment_link_sent' => [
        'sms' => ':gym፦ ለ:plan :amount እዚህ ይክፈሉ፦ :url',
    ],

    'lead_text' => [
        'sms' => ':gym: :text',
    ],

    'member_erasure_scheduled' => [
        'title' => 'መረጃዎ ይጠፋል',
        'body' => 'በጠየቁት መሰረት :gym መረጃዎን በ:erase_on ያጠፋል። ስህተት ከሆነ ከዚያ በፊት ለጂሙ ይንገሩ።',
        'sms' => ':gym፦ በጠየቁት መሰረት መረጃዎ በ:erase_on ይጠፋል። ስህተት ከሆነ ከዚያ በፊት ለጂሙ ይንገሩ።',
    ],

    'membership_expired' => [
        'title' => 'አባልነትዎ አብቅቷል',
        'body' => 'በ:gym ያለዎት የ:plan አባልነት :ends_on አብቅቷል። ስፖርትዎን ለመቀጠል ያድሱት።',
        'sms' => ':gym፦ የ:plan አባልነትዎ :ends_on አብቅቷል። ስፖርትዎን ለመቀጠል በመስተንግዶ ያድሱ።',
    ],

    'membership_frozen' => [
        'title' => 'አባልነትዎ ለጊዜው ቆሟል',
        'body' => 'በ:gym ያለዎት የ:plan አባልነት ከ:starts_on እስከ :ends_on ለጊዜው ቆሟል። አባልነትዎ አሁን :membership_ends_on ያበቃል።',
    ],

    'membership_extended_for_pause' => [
        'title' => 'አባልነትዎ ተራዝሟል',
        'body' => 'የ:gym አገልግሎት ለጊዜው ተቋርጦ ስለነበር የ:plan አባልነትዎ በእነዚያ :days ቀናት ተራዝሟል። አባልነትዎ አሁን :membership_ends_on ያበቃል።',
    ],

    'plan_changed' => [
        'title' => 'ጥቅልዎ አሁን :plan ነው',
        'body' => '{0} በ:gym ያለዎት ጥቅል አሁን :plan ነው፣ ከ:starts_on እስከ :ends_on። ላልተጠቀሙበት ከዋጋው የተቀነሰ፦ :credit። ቀሪ ዕዳ፦ :owed።|{1} በ:gym ያለዎት ጥቅል አሁን :plan ነው፣ ከ:starts_on እስከ :ends_on። ላልተጠቀሙበት ከዋጋው የተቀነሰ፦ :credit። ቀሪ ዕዳ፦ :owed። ቦታ የያዙበትን 1 የቡድን ስልጠና ስለማያካትት ቦታዎ ተለቋል።|[2,*] በ:gym ያለዎት ጥቅል አሁን :plan ነው፣ ከ:starts_on እስከ :ends_on። ላልተጠቀሙበት ከዋጋው የተቀነሰ፦ :credit። ቀሪ ዕዳ፦ :owed። ቦታ የያዙባቸውን :count የቡድን ስልጠናዎች ስለማያካትት ቦታዎችዎ ተለቀዋል።',
        'sms' => '{0} :gym፦ ጥቅልዎ አሁን :plan ነው፣ እስከ :ends_on። ላልተጠቀሙበት የተቀነሰ፦ :credit። ቀሪ ዕዳ፦ :owed።|{1} :gym፦ ጥቅልዎ አሁን :plan ነው፣ እስከ :ends_on። ላልተጠቀሙበት የተቀነሰ፦ :credit። ቀሪ ዕዳ፦ :owed። የያዙት 1 የቡድን ስልጠና ስለማይካተት ቦታዎ ተለቋል።|[2,*] :gym፦ ጥቅልዎ አሁን :plan ነው፣ እስከ :ends_on። ላልተጠቀሙበት የተቀነሰ፦ :credit። ቀሪ ዕዳ፦ :owed። የያዟቸው :count የቡድን ስልጠናዎች ስለማይካተቱ ቦታዎችዎ ተለቀዋል።',
    ],

    'plan_changed_with_refund' => [
        'title' => 'ጥቅልዎ አሁን :plan ነው',
        'body' => '{0} በ:gym ያለዎት ጥቅል አሁን :plan ነው፣ ከ:starts_on እስከ :ends_on፤ ባልተጠቀሙበት ገንዘብ ተከፍሏል። ጂሙ :refund ይመልስልዎታል።|{1} በ:gym ያለዎት ጥቅል አሁን :plan ነው፣ ከ:starts_on እስከ :ends_on፤ ባልተጠቀሙበት ገንዘብ ተከፍሏል። ጂሙ :refund ይመልስልዎታል። ቦታ የያዙበትን 1 የቡድን ስልጠና ስለማያካትት ቦታዎ ተለቋል።|[2,*] በ:gym ያለዎት ጥቅል አሁን :plan ነው፣ ከ:starts_on እስከ :ends_on፤ ባልተጠቀሙበት ገንዘብ ተከፍሏል። ጂሙ :refund ይመልስልዎታል። ቦታ የያዙባቸውን :count የቡድን ስልጠናዎች ስለማያካትት ቦታዎችዎ ተለቀዋል።',
        'sms' => '{0} :gym፦ ጥቅልዎ አሁን :plan ነው፣ እስከ :ends_on፤ ባልተጠቀሙበት ገንዘብ ተከፍሏል። :refund እንመልስልዎታለን።|{1} :gym፦ ጥቅልዎ አሁን :plan ነው፣ እስከ :ends_on፤ ባልተጠቀሙበት ገንዘብ ተከፍሏል። :refund እንመልስልዎታለን። የያዙት 1 የቡድን ስልጠና ስለማይካተት ቦታዎ ተለቋል።|[2,*] :gym፦ ጥቅልዎ አሁን :plan ነው፣ እስከ :ends_on፤ ባልተጠቀሙበት ገንዘብ ተከፍሏል። :refund እንመልስልዎታለን። የያዟቸው :count የቡድን ስልጠናዎች ስለማይካተቱ ቦታዎችዎ ተለቀዋል።',
    ],

    'payment_receipt' => [
        'title' => 'ደረሰኝ :receipt',
        'body' => 'ደረሰኝ :receipt፦ በ:gym ለ:plan :amount። የቀረ ዕዳ፦ :owed።',
        'sms' => ':gym ደረሰኝ :receipt፦ ለ:plan :amount። የቀረ ዕዳ፦ :owed። እናመሰግናለን።',
    ],

    'payment_succeeded' => [
        'title' => 'ክፍያዎ ደርሷል',
        'body' => 'በ:gym ለ:plan የከፈሉት :amount ተመዝግቧል።',
    ],

    'visit_denied' => [
        'title' => 'መግባት አልተፈቀደም',
        'body' => 'በ:branch መግባት አልቻሉም፦ :reason',
    ],

    'visits_running_low' => [
        'title' => 'አንድ ጉብኝት ብቻ ቀርቶዎታል',
        'body' => 'በ:gym ባለዎት የ:plan አባልነት አንድ ጉብኝት ብቻ ቀርቶዎታል። ስፖርትዎን ለመቀጠል ያድሱት።',
    ],

    'branch_closed' => [
        'title' => ':branch ዝግ ይሆናል',
        'body' => '{1} በ:gym የሚገኘው :branch :starts_on ዝግ ይሆናል፦ :reason።|[2,*] በ:gym የሚገኘው :branch ከ:starts_on እስከ :ends_on ዝግ ይሆናል፦ :reason።',
    ],

    'branch_hours_changed' => [
        'title' => ':branch በልዩ ሰዓት ይከፈታል',
        'body' => '{1} በ:gym የሚገኘው :branch :starts_on ከ:opens_at እስከ :closes_at ብቻ ክፍት ይሆናል፦ :reason።|[2,*] በ:gym የሚገኘው :branch ከ:starts_on እስከ :ends_on ከ:opens_at እስከ :closes_at ብቻ ክፍት ይሆናል፦ :reason።',
    ],

    'branch_reopened' => [
        'title' => ':branch እንደወትሮው ክፍት ነው',
        'body' => '{1} በ:gym የሚገኘው :branch :starts_on እንደወትሮው ክፍት ይሆናል።|[2,*] በ:gym የሚገኘው :branch ከ:starts_on እስከ :ends_on እንደወትሮው ክፍት ይሆናል።',
    ],

    'announcement' => [
        'title' => ':title',
        'body' => ':body',
    ],

    'training_session_booked' => [
        'title' => 'ክፍለ ጊዜ ተይዟል',
        'body' => 'በ:gym ከ:trainer ጋር ያለዎት ክፍለ ጊዜ :session_on በ:at ተይዟል።',
    ],

    'training_session_declined' => [
        'title' => 'ክፍለ ጊዜው አልተገኘም',
        'body' => 'በ:gym የሚገኙት :trainer :session_on በ:at ክፍለ ጊዜዎን መውሰድ አይችሉም። በመተግበሪያው ሌላ ሰዓት ይጠይቁ።',
    ],

    'training_session_cancelled' => [
        'title' => 'ክፍለ ጊዜ ተሰርዟል',
        'body' => 'በ:gym ከ:trainer ጋር :session_on በ:at የነበረዎት ክፍለ ጊዜ ተሰርዟል። እንደገና ለመያዝ ወደ ስልጠናዎ ተመልሷል።',
    ],

    // Member progress (ADR 0074).
    'progress_goal_reached' => [
        'title' => 'ግብዎ ተሳክቷል',
        'body' => 'በ:gym የ:target ግብዎን አሳክተዋል። እንኳን ደስ አለዎት!',
    ],

    'training_session_reminder' => [
        'title' => 'ክፍለ ጊዜ በ:at',
        'body' => 'በ:gym ከ:trainer ጋር ያለዎት ክፍለ ጊዜ :when በ:at ይጀምራል።',
    ],

    'when' => [
        'today' => 'ዛሬ',
        'on_day' => ':session_on',
    ],

    'class_place_given' => [
        'title' => 'በ:class ቦታ አግኝተዋል',
        'body' => 'በ:gym፣ :branch የሚካሄደው :class :session_on በ:at ቦታ ተለቋል፤ ቦታው የእርስዎ ነው።',
    ],

    'class_cancelled' => [
        'title' => ':class ተሰርዟል',
        'body' => 'በ:gym፣ :branch :session_on በ:at ሊካሄድ የነበረው :class ተሰርዟል፦ :reason',
    ],

    'class_changed' => [
        'title' => ':class ተቀይሯል',
        'body' => 'በ:gym፣ :branch የሚካሄደው :class አሁን :session_on በ:at ነው። ካልተመቸዎ ቦታዎን በመተግበሪያው ይሰርዙ።',
    ],

    'class_reminder' => [
        'title' => ':class በ:at',
        'body' => 'በ:gym፣ :branch ቦታ የያዙበት :class :when በ:at ይጀምራል።',
    ],

    'invoice_raised' => [
        'title' => 'የክፍያ መጠየቂያ :invoice፦ :total',
        'body' => ':gym የ:total የክፍያ መጠየቂያ :invoice ልከውልዎታል። በመስተንግዶ ወይም በመተግበሪያው ይክፈሉ።',
        'sms' => ':gym፦ የ:total የክፍያ መጠየቂያ :invoice። በመስተንግዶ ወይም በመተግበሪያው ይክፈሉ።',
    ],

    'invoice_due_soon' => [
        'title' => 'የክፍያ መጠየቂያ :invoice የመክፈያ ቀን ቀርቧል',
        'body' => 'ከ:gym የመጣው የክፍያ መጠየቂያ :invoice የመክፈያ ቀን :due_on ነው። ቀሪ ዕዳ፦ :owed። በመስተንግዶ ወይም በመተግበሪያው ይክፈሉ።',
        'sms' => ':gym፦ የክፍያ መጠየቂያ :invoice የመክፈያ ቀን :due_on ነው። ቀሪ ዕዳ፦ :owed። በመስተንግዶ ወይም በመተግበሪያው ይክፈሉ።',
    ],

    'invoice_due_today' => [
        'title' => 'የክፍያ መጠየቂያ :invoice የመክፈያ ቀን ዛሬ ነው',
        'body' => 'ከ:gym የመጣው የክፍያ መጠየቂያ :invoice የመክፈያ ቀን ዛሬ ነው። ቀሪ ዕዳ፦ :owed። በመስተንግዶ ወይም በመተግበሪያው ይክፈሉ።',
        'sms' => ':gym፦ የክፍያ መጠየቂያ :invoice የመክፈያ ቀን ዛሬ ነው። ቀሪ ዕዳ፦ :owed። በመስተንግዶ ወይም በመተግበሪያው ይክፈሉ።',
    ],

    'invoice_overdue' => [
        'title' => 'የክፍያ መጠየቂያ :invoice የመክፈያ ጊዜው አልፏል',
        'body' => 'ከ:gym የመጣው የክፍያ መጠየቂያ :invoice የመክፈያ ቀን :due_on ነበር። ቀሪ ዕዳ፦ :owed። በመስተንግዶ ወይም በመተግበሪያው ይክፈሉ።',
        'sms' => ':gym፦ የክፍያ መጠየቂያ :invoice የመክፈያ ቀን :due_on ነበር። ቀሪ ዕዳ፦ :owed። በመስተንግዶ ወይም በመተግበሪያው ይክፈሉ።',
    ],

    'parts_agreed' => [
        'title' => 'የ:for ክፍያ በዙር',
        'body' => '{1} የ:for ቀሪ ዕዳ :totalን እስከ :due_on ለመክፈል ከ:gym ጋር ተስማምተዋል። በመስተንግዶ ወይም በመተግበሪያው ይክፈሉ።|[2,*] የ:for ክፍያ :totalን በ:count ዙሮች ለመክፈል ከ:gym ጋር ተስማምተዋል። የመጀመሪያው ዙር :first የመክፈያ ቀኑ :due_on ነው። በመስተንግዶ ወይም በመተግበሪያው ይክፈሉ።',
        'sms' => '{1} :gym፦ የ:for ቀሪ ዕዳ :totalን እስከ :due_on ለመክፈል ተስማምተዋል።|[2,*] :gym፦ የ:for ክፍያ :totalን በ:count ዙሮች ለመክፈል ተስማምተዋል። የመጀመሪያው ዙር :first የመክፈያ ቀኑ :due_on ነው።',
    ],

    'part_due_soon' => [
        'title' => 'የ:for ቀጣይ ዙር የመክፈያ ቀን ቀርቧል',
        'body' => 'በ:gym የ:for ቀጣይ ዙር የመክፈያ ቀን :due_on ነው፦ :owed። በመስተንግዶ ወይም በመተግበሪያው ይክፈሉ።',
        'sms' => ':gym፦ የ:for ቀጣይ ዙር :owed የመክፈያ ቀን :due_on ነው። በመስተንግዶ ወይም በመተግበሪያው ይክፈሉ።',
    ],

    'part_due_today' => [
        'title' => 'የ:for ዙር የመክፈያ ቀን ዛሬ ነው',
        'body' => 'በ:gym የ:for ዙር የመክፈያ ቀን ዛሬ ነው፦ :owed። በመስተንግዶ ወይም በመተግበሪያው ይክፈሉ።',
        'sms' => ':gym፦ የ:for ዙር :owed የመክፈያ ቀን ዛሬ ነው። በመስተንግዶ ወይም በመተግበሪያው ይክፈሉ።',
    ],

    'part_late' => [
        'title' => 'የ:for ዙር የመክፈያ ጊዜው አልፏል',
        'body' => 'በ:gym የ:for ዙር የመክፈያ ቀን :due_on ነበር። ቀሪ ዕዳ፦ :owed። በመስተንግዶ ወይም በመተግበሪያው ይክፈሉ።',
        'sms' => ':gym፦ የ:for ዙር የመክፈያ ቀን :due_on ነበር። ቀሪ ዕዳ፦ :owed። በመስተንግዶ ወይም በመተግበሪያው ይክፈሉ።',
    ],

    'promo_code_given' => [
        'title' => 'ለእርስዎ የቅናሽ ኮድ',
        'body' => ':gym የቅናሽ ኮድ ሰጥቶዎታል፦ :code :discount ይቀንሳል። እስከ :ends_on ድረስ በመተግበሪያው ወይም በመስተንግዶ ይጠቀሙበት።',
        'sms' => ':gym፦ የቅናሽ ኮድዎ :code :discount ይቀንሳል። እስከ :ends_on ድረስ ይጠቀሙበት።',
    ],

    'referral_rewarded' => [
        'title' => 'የጋበዙት ሰው አባል ሆኗል፦ :discount ቅናሽ',
        'body' => 'የጋበዙት ሰው የ:gym አባል ሆኗል። እናመሰግናለን! ኮድዎ :code :discount ይቀንሳል። እስከ :ends_on ድረስ በመተግበሪያው ወይም በመስተንግዶ ይጠቀሙበት።',
        'sms' => ':gym፦ የጋበዙት ሰው አባል ሆኗል። እናመሰግናለን! ኮድዎ :code :discount ይቀንሳል። እስከ :ends_on ድረስ ይጠቀሙበት።',
    ],

    'training_running_low' => [
        'title' => 'ስልጠናዎ ሊያልቅ ነው',
        'body' => 'በ:gym ያለዎት የ:package ስልጠና ሊያልቅ ነው። ስልጠናዎን ለመቀጠል በመተግበሪያው ተጨማሪ ይግዙ።',
    ],

    'training_used_up' => [
        'title' => 'ስልጠናዎ አልቋል',
        'body' => 'በ:gym ያለዎትን የ:package ስልጠና ክፍለ ጊዜዎች በሙሉ ተጠቅመዋል። ስልጠናዎን ለመቀጠል በመተግበሪያው ተጨማሪ ይግዙ።',
    ],

    'training_ending' => [
        'title' => 'ስልጠናዎ በቅርቡ ያበቃል',
        'body' => '{1} በ:gym ያለዎት የ:package ስልጠና ነገ፣ :ends_on፣ ያበቃል። ያልያዟቸው ክፍለ ጊዜዎች፦ :left።|[2,*] በ:gym ያለዎት የ:package ስልጠና በ:count ቀን ውስጥ፣ :ends_on፣ ያበቃል። ያልያዟቸው ክፍለ ጊዜዎች፦ :left።',
        'sms' => ':gym፦ የ:package ስልጠናዎ :ends_on ያበቃል። ያልያዟቸው ክፍለ ጊዜዎች፦ :left።',
    ],

    'class_pass_running_low' => [
        'title' => 'ካርድዎ ሊያልቅ ነው',
        'body' => 'በ:gym ያለዎት የ:pass ካርድ ሊያልቅ ነው። በቡድን ስልጠና ለመቀጠል በመተግበሪያው ሌላ ካርድ ይግዙ።',
    ],

    'class_pass_used_up' => [
        'title' => 'ካርድዎ አልቋል',
        'body' => 'በ:gym ያለዎትን የ:pass ካርድ ስልጠናዎች በሙሉ ተጠቅመዋል። በቡድን ስልጠና ለመቀጠል በመተግበሪያው ሌላ ካርድ ይግዙ።',
    ],

    'class_pass_ending' => [
        'title' => 'ካርድዎ በቅርቡ ያበቃል',
        'body' => '{1} በ:gym ያለዎት የ:pass ካርድ ነገ፣ :ends_on፣ ያበቃል። ያልያዟቸው ስልጠናዎች፦ :left።|[2,*] በ:gym ያለዎት የ:pass ካርድ በ:count ቀን ውስጥ፣ :ends_on፣ ያበቃል። ያልያዟቸው ስልጠናዎች፦ :left።',
        'sms' => ':gym፦ የ:pass ካርድዎ :ends_on ያበቃል። ያልያዟቸው ስልጠናዎች፦ :left።',
    ],

    'reasons' => [
        'CREDENTIAL_INVALID' => 'QR ኮዱ አልታወቀም።',
        'CREDENTIAL_REVOKED' => 'የዚህ ስልክ QR ኮድ ተተክቷል። አዲስ ለማግኘት መተግበሪያውን ይክፈቱ።',
        'CODE_EXPIRED' => 'QR ኮዱ ጊዜው አልፎበታል። የስልክዎን ሰዓት ያረጋግጡ።',
        'CODE_ALREADY_USED' => 'ይህ QR ኮድ አስቀድሞ ተጠቅመውበታል።',
        'OUTSIDE_HOURS' => 'ቅርንጫፉ በዚህ ሰዓት ዝግ ነው።',
        'MEMBERSHIP_NONE' => 'ለዛሬ የሚሰራ አባልነት የለዎትም።',
        'MEMBERSHIP_EXPIRED' => 'አባልነትዎ አብቅቷል።',
        'MEMBERSHIP_FROZEN' => 'አባልነትዎ ዛሬ ለጊዜው ቆሟል።',
        'BRANCH_NOT_ALLOWED' => 'አባልነትዎ በዚህ ቅርንጫፍ አይሰራም።',
        'VISITS_USED_UP' => 'የአባልነትዎን ጉብኝቶች በሙሉ ተጠቅመዋል፣ ወይም የቀሩትን ለያዟቸው የቡድን ስልጠናዎች አስቀምጠዋል።',
        'ALREADY_CHECKED_IN' => 'ከ5 ደቂቃ በፊት ገብተዋል።',
    ],

];
