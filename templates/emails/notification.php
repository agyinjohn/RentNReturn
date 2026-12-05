<?php
/** @var string $appName @var string $appUrl @var string $name @var string $subjectLine @var string $message @var string $link */
$subject = $subjectLine;
$body = <<<TXT
Hi {$name},

{$message}

{$link}

— The {$appName} team

You get these emails because they are needed to run your bookings. You can change optional messages
(texts, news) in your profile: {$appUrl}/profile
TXT;
