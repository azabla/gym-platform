<?php

/*
| Amharic messages to staff, with the same keys and placeholders as
| lang/en/staff_notifications.php, for staff who chose Amharic. Words follow
| docs/amharic-glossary.md; dates come written out, the Ethiopian date with
| the Gregorian beside it, or the Ethiopian date alone in an SMS (ADR 0034,
| ADR 0041). For a fluent speaker to review.
*/

return [

    'staff_online_payment' => [
        'title' => 'በኦንላይን ተከፍሏል',
        'body' => ':member ለ:plan :amount በኦንላይን ከፍለዋል (ደረሰኝ :receipt)።',
        'sms' => ':gym፦ :member ለ:plan :amount በኦንላይን ከፍለዋል (ደረሰኝ :receipt)።',
    ],

    'staff_refund_needed' => [
        'title' => 'ገንዘብ መመለስ ያስፈልጋል',
        'body' => 'ቻፓ ከ:member ያልተገባ :amount ተቀብሏል። ከጂሙ የቻፓ ዳሽቦርድ ገንዘቡን ይመልሱ።',
        'sms' => ':gym፦ ገንዘብ መመለስ ያስፈልጋል። ቻፓ ከ:member ያልተገባ :amount ተቀብሏል። ከጂሙ የቻፓ ዳሽቦርድ ገንዘቡን ይመልሱ።',
    ],

    'staff_member_froze' => [
        'title' => 'በመተግበሪያው ለጊዜው ቆሟል',
        'body' => ':member የ:plan አባልነታቸውን በመተግበሪያው ከ:starts_on እስከ :ends_on ለጊዜው አቁመዋል። አባልነቱ አሁን :membership_ends_on ያበቃል።',
        'sms' => ':gym፦ :member የ:plan አባልነታቸውን በመተግበሪያው ከ:starts_on እስከ :ends_on አቁመዋል። አሁን :membership_ends_on ያበቃል።',
    ],

    'staff_member_ended_freeze' => [
        'title' => 'ቀድመው ተመልሰዋል',
        'body' => ':member የ:plan አባልነታቸውን ማቆም በመተግበሪያው ቀድመው አንስተዋል። አባልነቱ አሁን :membership_ends_on ያበቃል።',
        'sms' => ':gym፦ :member የ:plan አባልነታቸውን ማቆም ቀድመው አንስተዋል። አሁን :membership_ends_on ያበቃል።',
    ],

    'staff_members_to_call' => [
        'title' => 'የሚደወልላቸው አባላት',
        'body' => '{1} የሚደወልለት 1 አባል አለ፦ አባልነቱ በሚቀጥሉት 7 ቀናት ያበቃል፣ ከዚያ በኋላ ምንም አልተሸጠለትም።|[2,*] የሚደወልላቸው :count አባላት አሉ፦ አባልነታቸው በሚቀጥሉት 7 ቀናት ያበቃል፣ ከዚያ በኋላ ምንም አልተሸጠላቸውም።',
        'sms' => '{1} :gym፦ ዛሬ የሚደወልለት 1 አባል አለ፤ አባልነቱ በ7 ቀን ውስጥ ያበቃል።|[2,*] :gym፦ ዛሬ የሚደወልላቸው :count አባላት አሉ፤ አባልነታቸው በ7 ቀን ውስጥ ያበቃል።',
    ],

    // የሲስተሙ አገልግሎት ክፍያ፣ ለጂሙ ባለቤቶች ብቻ (ADR 0045)።

    'staff_bill_issued' => [
        'title' => 'አዲስ የአገልግሎት ክፍያ መጠየቂያ',
        'body' => 'ከ:starts_on እስከ :ends_on ያለው የ:amount የክፍያ መጠየቂያ :invoice የመክፈያ ቀኑ :due_on ነው። እስከ :pauses_on ካልተከፈለ ጂሙ ለጊዜው ይቋረጣል። እንዴት እንደሚከፈል በ«የአገልግሎት ክፍያ» ገጽ ይመልከቱ።',
        'sms' => ':gym፦ የ:amount የአገልግሎት ክፍያ መጠየቂያ :invoice የመክፈያ ቀኑ :due_on ነው። እስከ :pauses_on ካልተከፈለ ጂሙ ለጊዜው ይቋረጣል። ሲከፍሉ :invoice ብለው ይጻፉ።',
    ],

    'staff_bill_due_today' => [
        'title' => 'የአገልግሎት ክፍያ ዛሬ ይከፈላል',
        'body' => 'የክፍያ መጠየቂያ :invoice የመክፈያ ቀኑ ዛሬ ነው፦ ቀሪ ዕዳ :amount። እስከ :pauses_on ካልተከፈለ ጂሙ ለጊዜው ይቋረጣል።',
        'sms' => ':gym፦ የአገልግሎት ክፍያ መጠየቂያ :invoice የመክፈያ ቀኑ ዛሬ ነው፤ ቀሪ ዕዳ :amount። እስከ :pauses_on ካልተከፈለ ጂሙ ለጊዜው ይቋረጣል።',
    ],

    'staff_bill_overdue' => [
        'title' => 'የአገልግሎት ክፍያ የመክፈያ ጊዜው አልፏል',
        'body' => 'የክፍያ መጠየቂያ :invoice የመክፈያ ቀኑ :due_on ነበር፦ ቀሪ ዕዳ :amount። እስከ :pauses_on ካልተከፈለ ጂሙ ለጊዜው ይቋረጣል።',
        'sms' => ':gym፦ የአገልግሎት ክፍያ መጠየቂያ :invoice የመክፈያ ጊዜው አልፏል፤ ቀሪ ዕዳ :amount። እስከ :pauses_on ካልተከፈለ ጂሙ ለጊዜው ይቋረጣል።',
    ],

    'staff_bill_pauses_tomorrow' => [
        'title' => 'ጂሙ ነገ ለጊዜው ይቋረጣል',
        'body' => 'የክፍያ መጠየቂያ :invoice እስካሁን አልተከፈለም፦ :amount። ነገ ጂሙ ለጊዜው ይቋረጣል፦ ሰራተኞች መግባት አይችሉም፣ በሩና የአባላት መተግበሪያው ይቆማሉ። ጂሙ ክፍት እንዲቆይ ዛሬ ይክፈሉ።',
        'sms' => ':gym፦ የአገልግሎት ክፍያ መጠየቂያ :invoice አልተከፈለም፤ :amount። ዛሬ ካልተከፈለ ጂሙ ነገ ለጊዜው ይቋረጣል።',
    ],

    'staff_bill_paused' => [
        'title' => 'ጂሙ ባልተከፈለ ክፍያ ምክንያት ለጊዜው ተቋርጧል',
        'body' => 'የክፍያ መጠየቂያ :invoice ስላልተከፈለ ጂሙ ለጊዜው ተቋርጧል፦ ሰራተኞች መግባት አይችሉም፣ በሩና የአባላት መተግበሪያው ቆመዋል። ምንም አልተሰረዘም። :amount ሲከፍሉ ጂሙ በራሱ ይከፈታል።',
        'sms' => ':gym ለጊዜው ተቋርጧል፦ የአገልግሎት ክፍያ መጠየቂያ :invoice አልተከፈለም። :invoice ብለው :amount ሲከፍሉ በራሱ ይከፈታል።',
    ],

    'staff_bill_paid' => [
        'title' => 'የአገልግሎት ክፍያ ተከፍሏል',
        'body' => 'እናመሰግናለን፦ የ:amount የክፍያ መጠየቂያ :invoice ተከፍሏል።',
        'sms' => ':gym፦ እናመሰግናለን፤ የ:amount የአገልግሎት ክፍያ መጠየቂያ :invoice ተከፍሏል።',
    ],

    'staff_bill_paid_reopened' => [
        'title' => 'ተከፍሏል፦ ጂሙ እንደገና ተከፍቷል',
        'body' => 'እናመሰግናለን፦ የ:amount የክፍያ መጠየቂያ :invoice ተከፍሏል፣ ጂሙም እንደገና ተከፍቷል። ሰራተኞች መግባት ይችላሉ፣ በሩና የአባላት መተግበሪያው ይሰራሉ።',
        'sms' => ':gym፦ እናመሰግናለን፤ የአገልግሎት ክፍያ መጠየቂያ :invoice ተከፍሏል። ጂሙ እንደገና ተከፍቷል።',
    ],

    // የጂሙ የአገልግሎት ጥቅል፣ ለባለቤቶች ብቻ (ADR 0081)።

    'plan_parts' => [
        'opens' => 'አሁን የተከፈቱ፦ :features።',
        'ends' => 'እስከ :ends_on ብቻ የሚቆዩ፦ :features።',
        'ends_at_once' => 'ከእንግዲህ ያልተካተቱ፦ :features።',
        'lacks' => 'ከዚያ በኋላ የማይኖሩዎት፦ :features።',
        'over' => ':what፦ የሚፈቅደው :most፣ ያለዎት :now።',
    ],

    'staff_plan_changed' => [
        'title' => 'የአገልግሎት ጥቅልዎ አሁን :plan ነው',
        'body' => 'ጂሙ አሁን በ:plan ጥቅል ላይ ነው። :changes ዋጋው ከሚቀጥለው የክፍያ መጠየቂያዎ ጀምሮ ይሠራል። የመዘገቡት ምንም አይጠፋም። «የአገልግሎት ጥቅል» ገጽን ይመልከቱ።',
        'sms' => ':gym፦ የአገልግሎት ጥቅልዎ አሁን :plan ነው። :changes',
    ],

    'staff_plan_changed_same_features' => [
        'title' => 'የአገልግሎት ጥቅልዎ አሁን :plan ነው',
        'body' => 'ጂሙ አሁን በ:plan ጥቅል ላይ ነው፤ አገልግሎቶቹ እንደበፊቱ ናቸው። ዋጋው ከሚቀጥለው የክፍያ መጠየቂያዎ ጀምሮ ይሠራል። «የአገልግሎት ጥቅል» ገጽን ይመልከቱ።',
        'sms' => ':gym፦ የአገልግሎት ጥቅልዎ አሁን :plan ነው፤ አገልግሎቶቹ እንደበፊቱ ናቸው። ዋጋው ከሚቀጥለው የክፍያ መጠየቂያዎ ጀምሮ ይሠራል።',
    ],

    'staff_plan_declined' => [
        'title' => 'የ:plan ጥያቄዎ ተቀባይነት አላገኘም',
        'body' => 'የሲስተሙ አስተዳዳሪዎች የ:plan ጥቅል ጥያቄዎን አልተቀበሉትም። ጥቅልዎ እንዳለ ይቆያል፤ በ«የአገልግሎት ጥቅል» ገጽ እንደገና መጠየቅ ይችላሉ። ምክንያት፦ :reason',
        'sms' => ':gym፦ የ:plan ጥቅል ጥያቄዎ ተቀባይነት አላገኘም። ምክንያት፦ :reason',
    ],

    'staff_trial_ending' => [
        'title' => 'ነፃ ሙከራዎ :ends_on ያበቃል',
        'body' => 'ሁሉንም ነገር የያዘው ነፃ ሙከራ :ends_on ያበቃል። ከዚያ ጂሙ በ:plan ጥቅል ላይ ይሆናል። :changes ተጨማሪ እንዲኖርዎት በ«የአገልግሎት ጥቅል» ገጽ ከፍ ያለ ጥቅል ይጠይቁ።',
        'sms' => ':gym፦ ነፃ ሙከራው :ends_on ያበቃል፤ ከዚያ በ:plan ጥቅል ላይ ይሆናሉ። :changes ከሰራተኞች ፓነል ከፍ ያለ ጥቅል ይጠይቁ።',
    ],

    // Something the platform gave on top of the plan (ADR 0083).
    'extra_parts' => [
        'until' => 'እስከ :ends_on ይቆያል።',
        'no_end' => 'የሚያበቃበት ቀን የለውም።',
        'free' => 'ነፃ ነው።',
        'price' => 'በወር :amount፣ ከሚቀጥለው የክፍያ መጠየቂያዎ ጀምሮ።',
    ],

    'staff_extra_given' => [
        'title' => 'በአገልግሎት ጥቅልዎ ላይ የተጨመረ፦ :extra',
        'body' => 'የሲስተሙ አስተዳዳሪዎች በጥቅልዎ ላይ ይህን ጨምረዋል፦ :extra። :terms አሁኑኑ መጠቀም ይችላሉ። «የአገልግሎት ጥቅል» ገጽን ይመልከቱ።',
        'sms' => ':gym፦ የሲስተሙ አስተዳዳሪዎች በጥቅልዎ ላይ :extra ጨምረዋል። :terms',
    ],

    'staff_extra_ending' => [
        'title' => 'በጥቅልዎ ላይ የተጨመረው :ends_on ያበቃል',
        'body' => 'የሲስተሙ አስተዳዳሪዎች በጥቅልዎ ላይ የጨመሩት :ends_on ያበቃል፦ :extra። የመዘገቡት ምንም አይጠፋም። እንዲቀጥል በ«የአገልግሎት ጥቅል» ገጽ ከፍ ያለ ጥቅል ይጠይቁ፣ ወይም ለሲስተሙ አስተዳዳሪዎች ይደውሉ።',
        'sms' => ':gym፦ በጥቅልዎ ላይ የተጨመረው :extra :ends_on ያበቃል። እንዲቀጥል ከሰራተኞች ፓነል ከፍ ያለ ጥቅል ይጠይቁ ወይም ይደውሉልን።',
    ],

    'staff_extra_ended' => [
        'title' => 'በጥቅልዎ ላይ የተጨመረው አብቅቷል',
        'body' => 'የሲስተሙ አስተዳዳሪዎች በጥቅልዎ ላይ የጨመሩት አብቅቷል፦ :extra። የመዘገቡት ምንም አይጠፋም፤ የተጀመረውንም መጨረስ ይችላሉ። «የአገልግሎት ጥቅል» ገጽን ይመልከቱ።',
        'sms' => ':gym፦ የሲስተሙ አስተዳዳሪዎች በጥቅልዎ ላይ የጨመሩት :extra አብቅቷል። የመዘገቡት ምንም አይጠፋም።',
    ],

    // The SMS a gym may send in a month (ADR 0084).
    'staff_sms_nearly_out' => [
        'title' => 'የ:pay_month ኤስኤምኤስዎ ሊያልቅ ነው',
        'body' => 'ጂምዎ የአገልግሎት ጥቅልዎ በወር ከሚፈቅደው :most ኤስኤምኤስ ከ80% በላይ ልኳል። ሲያልቅ ማስታወሻዎችና ደረሰኞች እስከ :starts_on ድረስ በመተግበሪያው ብቻ ይደርሳሉ። በ«የአገልግሎት ጥቅል» ገጽ ከፍ ያለ ጥቅል ይጠይቁ።',
        'sms' => ':gym፦ ከ:pay_month :most ኤስኤምኤስዎ ከ80% በላይ ተልኳል።',
    ],

    'staff_sms_out' => [
        'title' => 'የ:pay_month ኤስኤምኤስዎ አልቋል',
        'body' => 'ጂምዎ የአገልግሎት ጥቅልዎ በወር የሚፈቅደውን :most ኤስኤምኤስ ተጠቅሟል። እስከ :starts_on ድረስ ማስታወሻዎችና ደረሰኞች በመተግበሪያው ብቻ ይደርሳሉ፤ የመግቢያ ኮዶችና የክፍያ ሊንኮች ግን በኤስኤምኤስ ይላካሉ። በ«የአገልግሎት ጥቅል» ገጽ ከፍ ያለ ጥቅል ይጠይቁ።',
        'sms' => ':gym፦ የ:pay_month :most ኤስኤምኤስዎ አልቋል።',
    ],

    'staff_gym_closed' => [
        'title' => 'ጂሙ ከሲስተሙ ተዘግቷል',
        'body' => 'ጂሙ ከሲስተሙ ተዘግቷል። አባላቱን፣ የተሸጡ አባልነቶችን፣ ክፍያዎችንና ወጪዎችን እስከ :erase_on ድረስ ለማውረድ ወደ ሰራተኞች ፓነል ይግቡ፤ ከዚያ ይጠፋሉ።',
        'sms' => ':gym ከሲስተሙ ተዘግቷል። ባለቤቶች፦ መረጃዎን እስከ :erase_on ድረስ ከሰራተኞች ፓነል ያውርዱ፤ ከዚያ ይጠፋል።',
    ],

    'staff_gym_erased_soon' => [
        'title' => 'የጂሙ መረጃ በአንድ ሳምንት ውስጥ ይጠፋል',
        'body' => 'በ:erase_on የተዘጋው ጂም አባላት፣ ሰራተኞችና ዝርዝሮቻቸው ይጠፋሉ። ከዚያ በፊት መረጃውን ለማውረድ ወደ ሰራተኞች ፓነል ይግቡ።',
        'sms' => ':gym፦ መረጃው በ:erase_on ይጠፋል። ባለቤቶች፦ ከዚያ በፊት ከሰራተኞች ፓነል ያውርዱ።',
    ],

    'staff_turned_away' => [
        'title' => 'በበሩ መግባት ተከልክሏል',
        'body' => ':member በ:branch መግባት ተከልክለዋል፦ :reason።',
        'sms' => ':gym፦ :member በ:branch መግባት ተከልክለዋል፦ :reason።',
    ],

    'staff_session_asked' => [
        'title' => 'ክፍለ ጊዜ ተጠይቋል',
        'body' => ':member :session_on በ:at ክፍለ ጊዜ ጠይቀዋል። በክፍለ ጊዜዎች ገጽ ያረጋግጡ ወይም ውድቅ ያድርጉ።',
        'sms' => ':gym፦ :member :session_on በ:at ክፍለ ጊዜ ጠይቀዋል። በሰራተኞች መተግበሪያ ያረጋግጡ ወይም ውድቅ ያድርጉ።',
    ],

    'staff_new_client' => [
        'title' => 'አዲስ ሰልጣኝ',
        'body' => ':member ከእርስዎ ጋር :package በመተግበሪያው ገዝተዋል፤ ከ:starts_on ጀምሮ።',
        'sms' => ':gym፦ :member ከእርስዎ ጋር :package በመተግበሪያው ገዝተዋል፤ ከ:starts_on ጀምሮ።',
    ],

    'staff_session_cancelled' => [
        'title' => 'አባሉ ክፍለ ጊዜውን ሰርዘዋል',
        'body' => ':member :session_on በ:at የነበራቸውን ክፍለ ጊዜ ሰርዘዋል።',
        'sms' => ':gym፦ :member :session_on በ:at የነበራቸውን ክፍለ ጊዜ ሰርዘዋል።',
    ],

    'staff_support_visit' => [
        'title' => 'የሲስተሙ አስተዳዳሪዎች ፓነልዎን ከፍተዋል',
        'body' => 'ከሲስተሙ አስተዳዳሪዎች :admin ለመርዳት የጂምዎን የሰራተኞች ፓነል ለማየት ብቻ እስከ :until ከፍተዋል። ምክንያት፦ :reason',
        'sms' => ':gym፦ የሲስተሙ አስተዳዳሪ (:admin) የሰራተኞች ፓነልዎን ለማየት ብቻ እስከ :until ከፍተዋል። ምክንያት፦ :reason',
    ],

    'staff_classes_need_a_trainer' => [
        'title' => 'የቡድን ስልጠናዎች አሰልጣኝ ይፈልጋሉ',
        'body' => '{1} :trainer እረፍት ላይ ስለሆኑ በ:branch :session_on በ:at ያለው :class አሰልጣኝ የለውም። በየቡድን ስልጠናዎች ገጽ ሌላ አሰልጣኝ ይመድቡ።|[2,*] :trainer እረፍት ላይ ስለሆኑ በ:branch :count የቡድን ስልጠናዎች አሰልጣኝ የላቸውም፤ የመጀመሪያው :class :session_on በ:at ነው። በየቡድን ስልጠናዎች ገጽ ሌላ አሰልጣኝ ይመድቡ።',
        'sms' => '{1} :gym፦ :trainer እረፍት ላይ ስለሆኑ በ:branch :session_on በ:at ያለው :class አሰልጣኝ የለውም።|[2,*] :gym፦ :trainer እረፍት ላይ ስለሆኑ በ:branch :count የቡድን ስልጠናዎች አሰልጣኝ የላቸውም፤ የመጀመሪያው :session_on በ:at ነው።',
    ],

    'staff_cash_handed_over' => [
        'title' => 'ጥሬ ገንዘብ ተረክበዋል፦ :amount',
        'body' => ':from በ:branch :amount አስረክበውዎታል። በገንዘብ > ርክክቦች ስር መረከብዎን ያረጋግጡ።',
        'sms' => ':gym፦ :from በ:branch :amount አስረክበውዎታል። በፓነሉ ውስጥ ያረጋግጡ።',
    ],

    'staff_new_lead' => [
        'title' => 'አዲስ የኦንላይን ምዝገባ',
        'body' => 'አንድ ሰው ለ:place በኦንላይን ተመዝግቧል። ለመደወል ተጠባባቂ ደንበኛውን ይክፈቱ።',
        'sms' => ':gym፦ አንድ ሰው ለ:place በኦንላይን ተመዝግቧል። ለመደወል በፓነሉ ውስጥ ተጠባባቂ ደንበኞችን ይክፈቱ።',
    ],

    'staff_week_changed' => [
        'title' => 'ሳምንታዊ ፈረቃዎ ተቀይሯል',
        'body' => '{0} :by ሳምንታዊ ፈረቃዎን ቀይረዋል። በሚቀጥሉት አራት ሳምንታት ፈረቃ የለዎትም።|{1} :by ሳምንታዊ ፈረቃዎን ቀይረዋል። ቀጣዩ ፈረቃዎ :session_on ከ:from እስከ :until በ:branch ነው።',
        'sms' => '{0} :gym፦ :by ሳምንታዊ ፈረቃዎን ቀይረዋል። በሚቀጥሉት አራት ሳምንታት ፈረቃ የለዎትም።|{1} :gym፦ :by ሳምንታዊ ፈረቃዎን ቀይረዋል። ቀጣዩ :session_on ከ:from እስከ :until በ:branch ነው።',
    ],

    'staff_day_changed' => [
        'title' => 'ፈረቃዎ ተቀይሯል',
        'body' => '{0} :by የ:starts_on ፈረቃዎን ቀይረዋል። በዚያ ቀን አይሰሩም።|{1} :by የ:starts_on ፈረቃዎን ቀይረዋል። ከ:from እስከ :until በ:branch ይሰራሉ።|[2,*] :by የ:starts_on ፈረቃዎን ቀይረዋል። :count ፈረቃዎች አሉዎት፤ የመጀመሪያው ከ:from እስከ :until በ:branch ነው።',
        'sms' => '{0} :gym፦ :by የ:starts_on ፈረቃዎን ቀይረዋል። በዚያ ቀን አይሰሩም።|{1} :gym፦ :by የ:starts_on ፈረቃዎን ቀይረዋል። ከ:from እስከ :until በ:branch ይሰራሉ።|[2,*] :gym፦ :by የ:starts_on ፈረቃዎን ቀይረዋል። :count ፈረቃዎች አሉዎት፤ የመጀመሪያው ከ:from እስከ :until በ:branch ነው።',
    ],

    'staff_days_changed' => [
        'title' => 'ፈረቃዎችዎ ተቀይረዋል',
        'body' => '{0} :by ከ:starts_on እስከ :ends_on ያሉ ፈረቃዎችዎን ቀይረዋል። በእነዚህ ቀናት አይሰሩም።|{1} :by ከ:starts_on እስከ :ends_on ያሉ ፈረቃዎችዎን ቀይረዋል። በእነዚህ ቀናት 1 ፈረቃ አለዎት።|[2,*] :by ከ:starts_on እስከ :ends_on ያሉ ፈረቃዎችዎን ቀይረዋል። በእነዚህ ቀናት :count ፈረቃዎች አሉዎት።',
        'sms' => '{0} :gym፦ :by ከ:starts_on እስከ :ends_on ያሉ ፈረቃዎችዎን ቀይረዋል። በእነዚህ ቀናት አይሰሩም።|{1} :gym፦ :by ከ:starts_on እስከ :ends_on ያሉ ፈረቃዎችዎን ቀይረዋል። በእነዚህ ቀናት 1 ፈረቃ አለዎት።|[2,*] :gym፦ :by ከ:starts_on እስከ :ends_on ያሉ ፈረቃዎችዎን ቀይረዋል። በእነዚህ ቀናት :count ፈረቃዎች አሉዎት።',
    ],

    'staff_time_off_asked' => [
        'title' => 'የእረፍት ጥያቄ',
        'body' => '{1} :name በ:starts_on እረፍት ጠይቀዋል።|[2,*] :name ከ:starts_on እስከ :ends_on እረፍት ጠይቀዋል።',
    ],

    'staff_time_off_approved' => [
        'title' => 'እረፍትዎ ጸድቋል',
        'body' => '{1} :by የ:starts_on እረፍትዎን አጽድቀዋል።|[2,*] :by ከ:starts_on እስከ :ends_on ያለውን እረፍትዎን አጽድቀዋል።',
    ],

    'staff_time_off_refused' => [
        'title' => 'እረፍትዎ አልተፈቀደም',
        'body' => '{1} :by የ:starts_on እረፍትዎን አልፈቀዱም። ፈረቃዎ እንዳለ ይቆያል።|[2,*] :by ከ:starts_on እስከ :ends_on ያለውን እረፍትዎን አልፈቀዱም። ፈረቃዎችዎ እንዳሉ ይቆያሉ።',
    ],

    'one_shift' => ':starts_on ከ:from–:until በ:branch',

    'staff_swap_asked' => [
        'title' => 'ፈረቃ ይወስዳሉ?',
        'body' => ':name ይህን ፈረቃቸውን እንዲወስዱላቸው ጠይቀዋል፦ :shift።',
    ],

    'staff_exchange_asked' => [
        'title' => 'ፈረቃ ይቀያየራሉ?',
        'body' => ':name ፈረቃ እንድትቀያየሩ ጠይቀዋል፦ እርስዎ :shift ይሰራሉ፤ እነሱ ደግሞ :back ይሰራሉ።',
    ],

    'staff_shift_offered' => [
        'title' => 'የሚወሰድ ፈረቃ',
        'body' => ':name :shift አቅርበዋል። መጀመሪያ የተስማማው ባለቤት ወይም ስራ አስኪያጅ ሲያጸድቅ ያገኘዋል።',
    ],

    'staff_swap_accepted' => [
        'title' => ':colleague ተስማምተዋል',
        'body' => ':colleague ከእርስዎ ጋር :shift ለመቀያየር ተስማምተዋል። አሁን የባለቤት ወይም የስራ አስኪያጅ ማጽደቅ ይጠበቃል።',
    ],

    'staff_swap_declined' => [
        'title' => ':colleague መቀያየር አይችሉም',
        'body' => ':colleague ከእርስዎ ጋር :shift መቀያየር አይችሉም። ፈረቃዎችዎ እንዳሉ ይቆያሉ።',
    ],

    'staff_swap_withdrawn' => [
        'title' => 'የፈረቃ ቅያሬው ተመልሷል',
        'body' => ':name የ:shift የፈረቃ ቅያሬ ጥያቄያቸውን መልሰዋል። ፈረቃዎችዎ እንዳሉ ይቆያሉ።',
    ],

    'staff_swap_to_approve' => [
        'title' => 'የሚጸድቅ የፈረቃ ቅያሬ',
        'body' => ':name እና :colleague :shift ለመቀያየር ተስማምተዋል። የእርስዎን ማጽደቅ ይጠብቃል።',
    ],

    'staff_swap_approved' => [
        'title' => 'የፈረቃ ቅያሬው ጸድቋል',
        'body' => ':by የፈረቃ ቅያሬውን አጽድቀዋል። በ:name ምትክ :colleague :shift ይሰራሉ።',
    ],

    'staff_exchange_approved' => [
        'title' => 'የፈረቃ ቅያሬው ጸድቋል',
        'body' => ':by የፈረቃ ቅያሬውን አጽድቀዋል። :colleague :shift ይሰራሉ፤ :name ደግሞ :back ይሰራሉ።',
    ],

    'staff_swap_refused' => [
        'title' => 'የፈረቃ ቅያሬው አልተፈቀደም',
        'body' => ':by የ:shift የፈረቃ ቅያሬን አልፈቀዱም። ፈረቃዎችዎ እንዳሉ ይቆያሉ።',
    ],

    'staff_late' => [
        'title' => ':name አርፍደዋል',
        'body' => ':name በ:branch መግቢያቸውን አልመዘገቡም። ፈረቃው በ:from ጀምሯል።',
        'sms' => ':gym፦ :name በ:branch መግቢያቸውን አልመዘገቡም። ፈረቃው በ:from ጀምሯል።',
    ],

    'staff_pay_to_approve' => [
        'title' => 'የሚጸድቅ የሰራተኞች ደመወዝ',
        'body' => ':by የ:pay_month የሰራተኞች ደመወዝ እንዲያጸድቁ ልከዋል።',
        'sms' => ':gym፦ :by የ:pay_month የሰራተኞች ደመወዝ እንዲያጸድቁ ልከዋል። በፓነሉ ውስጥ የሰራተኞች ደመወዝን ይክፈቱ።',
    ],

    'staff_paid' => [
        'title' => 'የ:pay_month ደመወዝዎ',
        'body' => '{0} የ:pay_month የደመወዝ ወረቀትዎ በ«የእኔ ደመወዝ» ስር ዝግጁ ነው።|{1} የ:pay_month ደመወዝዎ ተከፍሏል። የደመወዝ ወረቀትዎ በ«የእኔ ደመወዝ» ስር ይገኛል።',
        'sms' => '{0} :gym፦ የ:pay_month የደመወዝ ወረቀትዎ ዝግጁ ነው። በፓነሉ ውስጥ «የእኔ ደመወዝ»ን ይክፈቱ።|{1} :gym፦ የ:pay_month ደመወዝዎ ተከፍሏል። የደመወዝ ወረቀትዎ በፓነሉ ውስጥ በ«የእኔ ደመወዝ» ስር ይገኛል።',
    ],

    'staff_payment_undone' => [
        'title' => 'የ:pay_month ደመወዝዎ',
        'body' => 'የ:pay_month ደመወዝዎ እንደተከፈለ የተመዘገበው በስህተት ነው። ገና አልተከፈለም፤ ሲከፈል መልዕክት ይደርስዎታል።',
        'sms' => ':gym፦ የ:pay_month ደመወዝዎ እንደተከፈለ የተመዘገበው በስህተት ነው። ገና አልተከፈለም፤ ሲከፈል መልዕክት ይደርስዎታል።',
    ],

    'staff_advance_given' => [
        'title' => 'የደመወዝ ቅድሚያ',
        'body' => 'የደመወዝ ቅድሚያ ተሰጥቶዎታል። ከ:pay_month ጀምሮ ከደመወዝዎ ይቀነሳል።',
        'sms' => ':gym፦ የደመወዝ ቅድሚያ ተሰጥቶዎታል። ከ:pay_month ጀምሮ ከደመወዝዎ ይቀነሳል።',
    ],

    'staff_pay_account_to_confirm' => [
        'title' => 'የሚረጋገጥ የባንክ ሂሳብ',
        'body' => 'ደመወዝ ወደ :name የባንክ ሂሳብ ከመላኩ በፊት፣ በ:last_four የሚያበቃው ሂሳባቸው ማረጋገጫዎን እየጠበቀ ነው።',
    ],

    'staff_pay_account_entered' => [
        'title' => 'የደመወዝ የባንክ ሂሳብዎ',
        'body' => ':by ለደመወዝዎ በ:last_four የሚያበቃ የባንክ ሂሳብ አስገብተዋል። ባለቤት ሊያረጋግጠው ይገባል። የእርስዎ ካልሆነ ይንገሯቸው።',
    ],

    'staff_pay_account_set' => [
        'title' => 'የደመወዝ የባንክ ሂሳብዎ',
        'body' => ':by ደመወዝዎ የሚላክበትን የባንክ ሂሳብ ቀይረዋል፦ በ:last_four ያበቃል። የእርስዎ ካልሆነ ይንገሯቸው።',
    ],

    'staff_pay_account_confirmed' => [
        'title' => 'የባንክ ሂሳብዎ ተረጋግጧል',
        'body' => ':by በ:last_four የሚያበቃውን የባንክ ሂሳብዎን አረጋግጠዋል። ደመወዝዎ ከአሁን ጀምሮ ወደዚያ ይላካል።',
    ],

    'staff_pay_account_refused' => [
        'title' => 'የባንክ ሂሳብዎ ተቀባይነት አላገኘም',
        'body' => ':by በ:last_four የሚያበቃውን የባንክ ሂሳብዎን ውድቅ አድርገዋል። ምክንያቱን በ«የእኔ ደመወዝ» ስር ይመልከቱና እንደገና ያስገቡ።',
    ],

    'staff_pay_account_removed' => [
        'title' => 'የባንክ ሂሳብዎ ተወግዷል',
        'body' => ':by በ:last_four የሚያበቃውን የባንክ ሂሳብዎን አስወግደዋል። በ«የእኔ ደመወዝ» ስር ሌላ ያስገቡ።',
    ],

    'staff_repeat_stopped' => [
        'title' => 'መደጋገሙ ቆሟል፦ :name',
        'body' => 'የአባላት ምድቡ :audience ወደ ማህደር ስለገባ :name መደጋገሙን አቁሟል። በሌላ የአባላት ምድብ እንደገና ይጀምሩት።',
        'sms' => ':gym፦ :name መደጋገሙን አቁሟል፤ የአባላት ምድቡ :audience ወደ ማህደር ገብቷል።',
    ],

    'staff_offer_not_given' => [
        'title' => 'የቅናሽ ዘመቻው አልተሰጠም፦ :offer',
        'body' => ':offer አልተሰጠም፦ :audience አሁን :count አባላት አሉት፤ አንድ የቅናሽ ዘመቻ ቢበዛ ለ500 ይሰጣል። የአባላት ምድቡን አጥብበው እንደገና ያቅዱት።',
        'sms' => ':gym፦ :offer አልተሰጠም፦ :audience :count አባላት አሉት፤ ከ500 በላይ ነው።',
    ],

    'staff_offer_given' => [
        'title' => 'የቅናሽ ዘመቻ ተሰጥቷል፦ :offer',
        'body' => '{0} የ:offer ጊዜ ደርሶ ነበር፣ ግን ኮድ ሊሰጠው የሚችል አባል አልነበረም (:skipped ታልፈዋል)።|{1} :offer ተሰጥቷል፦ 1 አባል የራሱን ኮድ አግኝቷል፣ :skipped ታልፈዋል።|[2,*] :offer ተሰጥቷል፦ :count አባላት የራሳቸውን ኮድ አግኝተዋል፣ :skipped ታልፈዋል።',
        'sms' => '{0} :gym፦ የ:offer ጊዜ ደርሶ ነበር፣ ግን ኮድ ሊሰጠው የሚችል አባል አልነበረም።|{1} :gym፦ :offer ለ1 አባል ተሰጥቷል።|[2,*] :gym፦ :offer ለ:count አባላት ተሰጥቷል።',
    ],

];
