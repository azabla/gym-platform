<?php

/*
| Amharic texts about signing in and staff accounts, with the same keys and
| placeholders as lang/en/sms.php. Words follow docs/amharic-glossary.md
| (ADR 0034, ADR 0041). For a fluent speaker to review.
*/

return [

    'sign_in_code' => 'የ:app መግቢያ ኮድዎ :code ነው። በ:minutes ደቂቃ ውስጥ ያበቃል። ለማንም አያጋሩት።',

    'password_invite' => ':gym በ:app ላይ እንደ ሰራተኛ አክሎዎታል። በ7 ቀን ውስጥ የይለፍ ቃልዎን ያዘጋጁ፦ :url',

    'password_reset' => 'የ:app ሰራተኛ የይለፍ ቃልዎን በ60 ደቂቃ ውስጥ ይቀይሩ፦ :url ይህን ካልጠየቁ ችላ ይበሉት።',

    // For the platform's own admins (ADR 0083).
    'platform_admin_invite' => 'የ:app አስተዳዳሪ ሆነው ታክለዋል። በ7 ቀን ውስጥ የይለፍ ቃልዎን ያዘጋጁ፦ :url',

    'platform_admin_added' => 'የ:app አስተዳዳሪ ሆነው ታክለዋል። :url ላይ በስልክ ቁጥርዎና በይለፍ ቃልዎ ይግቡ።',

    // What is wrong with the system, for the platform's admins (ADR 0084).
    'problems' => [
        'failed_jobs' => '{1} ባለፉት 24 ሰዓታት 1 የሲስተም ስራ አልተሳካም።|[2,*] ባለፉት 24 ሰዓታት :count የሲስተም ስራዎች አልተሳኩም።',
        'jobs_waiting' => '{1} የሲስተም ስራዎች ለ1 ደቂቃ እየጠበቁ ነው።|[2,*] የሲስተም ስራዎች ለ:count ደቂቃ እየጠበቁ ነው።',
        'queue_unreachable' => 'የሲስተም ስራዎች ወረፋ አይገኝም።',
        'scheduled_failed' => 'በጊዜ የሚሰራው ስራ :command አልተሳካም።',
        'scheduled_late' => 'በጊዜ የሚሰራው ስራ :command ዘግይቷል።',
        'sms_failing' => 'ኤስኤምኤስ እየተላከ አይደለም፦ ባለፈው አንድ ሰዓት :count አልተሳኩም።',
    ],

    'problem' => ':app፦ :problem :url ይመልከቱ።',

    'problem_and_more' => ':app፦ :problem ሌሎች :more ችግሮችም አሉ። :url ይመልከቱ።',

    'staff_added' => ':gym በ:app ላይ እንደ ሰራተኛ አክሎዎታል። :url ላይ በስልክ ቁጥርዎና በይለፍ ቃልዎ ይግቡ።',

];
