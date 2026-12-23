<?php
// VYGENEROVÁNO z packages/defender/src/waf-auto.ts (npx tsx scripts/gen-wp-stit.ts). Neupravovat ručně.
return array(
    'podezrele' => "\x01" . '[\'"`()=;<|&$\\n%\\\\]|\\.\\.|\\/\\/|\\/etc\\/|union|_schema|pg_catalog|sqlite_master|169\\.254|100\\.100|metadata\\.google|fd00:' . "\x01iD",
    'text' => "\x01" . '^(?:text|message|comments?|note|notes|title|subject|description|desc|summary|bio|about|review|reviews|feedback|reply|answer|question|caption|post|zprava|komentar|popis\\w*|pozn\\w*|text\\w*|perex|excerpt|\\w+(?:description|comments?|message|notes?))$' . "\x01iD",
    'tajne' => "\x01" . 'passw|passwd|passphrase|passcode|^pass$|heslo|secret|token|csrf|signature|^otp$|credential|api_?key|private_?key|^card|^cvc$|^cvv$' . "\x01iD",
    'jiste' => array(
        array('sql_injection', "\x01" . '\\bunion\\s+(?:all\\s+)?select\\b\\s*(?:[\\w\'"@().*]+\\s*(?:,|--|#|\\/\\*)|\\d+\\s*$|null\\b|[\\s\\S]{0,200}\\bfrom\\b)' . "\x01iD", null),
        array('sql_injection', "\x01" . '[\'"`)]\\s*(?:or|and|\\|\\||&&)\\s*\\(?\\s*(?:([\'"`]?)(\\w*)\\1\\s*(?:=|\\blike\\b)\\s*\\1\\2(?!\\w)|\\d+\\s*=\\s*\\d+)' . "\x01iD", null),
        array('sql_injection', "\x01" . '[\'"]\\s*\\)*\\s*(?:and|or|order\\s+by|group\\s+by|having)\\b[\\s\\S]{1,300}?(?:--[\\s-]*|#\\s*)$' . "\x01iD", null),
        array('sql_injection', "\x01" . '(?:^|[=<>+|,]|\\b(?:and|or|not|in|exists)\\b)\\s*\\(\\s*select\\b[\\s\\S]{1,200}?\\bfrom\\b\\s*[\\w(]' . "\x01iD", null),
        array('sql_injection', "\x01" . '^\\s*-?\\d+\\s*\\)*\\s+(?:or|and)\\s+\\(?\\s*([\'"]?)(\\w+)\\1\\s*=\\s*\\1\\2(?!\\w)' . "\x01iD", null),
        array('sql_injection', "\x01" . '^[\\w@.+-]{0,64}[\'"`]\\s*\\)*\\s*(?:--(?:\\s|$)|#\\s*$|\\/\\*)' . "\x01D", null),
        array('sql_injection', "\x01" . ';\\s*(?:drop\\s+(?:table|database|schema|view|user)|truncate\\s+(?:table\\s+)?\\w|delete\\s+from|insert\\s+into|update\\s+\\w+\\s+set|alter\\s+table|create\\s+table|exec(?:ute)?\\s+xp_)' . "\x01iD", null),
        array('sql_injection', "\x01" . '(?:[\'"`;)(|+]|^\\s*-?\\d+|\\b(?:or|and|select))\\s*(?:(?:pg_)?sleep\\s*\\(\\s*\\d|waitfor\\s+delay\\s|benchmark\\s*\\(\\s*\\d{4,})' . "\x01iD", null),
        array('xss', "\x01" . '<\\s*script\\b(?:[^<>]{0,400}\\bsrc\\s*=|(?:(?!<\\s*script)[^>])*>(?:(?!<\\s*script)[\\s\\S]){0,200}?[(=`]|(?:(?!<\\s*script)[^>])*>(?:(?!<\\s*script)[\\s\\S])*?<\\s*\\/\\s*script)' . "\x01iD", "\x01" . '<\\s*script\\b(?:[^<>]{0,400}\\bsrc\\s*=|(?:(?!<\\s*script)[^>])*>(?:(?!<\\s*script)[\\s\\S])*?<\\s*\\/\\s*script)' . "\x01iD"),
        array('xss', "\x01" . '<\\s?[a-z][\\w-]{0,30}\\b[^<>]{0,400}[\\s"\'\\/]on[a-z]{3,24}\\s*=' . "\x01iD", null),
        array('xss', "\x01" . '(?:href|src|action|formaction|data)\\s*=\\s*[\'"]?\\s*javascript\\s*:' . "\x01iD", null),
        array('command_injection', "\x01" . '(?:;|\\|\\|?|&&?|`|\\$\\(|\\n)\\s*(?:\\/(?:usr\\/)?bin\\/)?(?:cat|ls|curl|wget|nc|ncat|bash|sh|python\\d?|perl|rm|chmod|ping|nslookup|sleep)(?:(?:\\s+|\\$\\{?IFS\\}?|<)\\s*(?:-{1,2}\\w|["\']?[\\/~.$]|https?:|\\d{1,3}\\.\\d|[\\w-]+\\.[a-z]{2,})|\\s+\\d+\\s*(?:$|[;&|`)]))' . "\x01D", null),
        array('command_injection', "\x01" . '(?:\\$\\(|(?:^|[^\\s`])`)\\s*(?:id|whoami|uname|ls|pwd|hostname)(?:\\s+-\\w+)?\\s*[)`]' . "\x01D", null),
        array('command_injection', "\x01" . '^(?:[\\d.:]*|[\\w-]+\\.[\\w.-]+)\\s*(?:;|\\|\\|?|&&?|\\n)\\s*(?:id|whoami|uname|ls|pwd|hostname)(?:\\s+-\\w+)?\\s*[;#]?\\s*$' . "\x01D", null),
        array('path_traversal', "\x01" . '(?<![.\\\\/])(?:\\.{2,4}[\\\\/]{1,4}){2,40}(?:etc|proc|var|root|home|usr|windows|winnt|boot\\.ini|\\.env|\\.git|\\.ssh|\\.aws)\\b' . "\x01iD", null),
        array('path_traversal', "\x01" . '(?:\\.{2,4}[\\\\/]{1,4}){4}' . "\x01D", null),
        array('path_traversal', "\x01" . '^(?:file:\\/\\/)?\\/etc\\/(?:passwd|shadow)\\b' . "\x01iD", null),
        array('ssrf', "\x01" . '^\\s*(?:https?:)?\\/\\/(?:[^\\s\\/@]*@)?(?:169\\.254\\.169\\.254|metadata\\.google\\.internal|100\\.100\\.100\\.200|\\[?fd00:ec2::254\\]?)(?:[:\\/?#]|\\s*$)' . "\x01iD", null),
    ),
);
