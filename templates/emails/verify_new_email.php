<?php
/** @var string $appName @var string $name @var string $link */
$subject = 'Confirm your new email address for ' . $appName;
$body = <<<TXT
Hi {$name},

Please confirm this as the new email address for your {$appName} account:

{$link}

The link expires in 24 hours. If you did not ask for this, ignore this email — nothing will change.

— The {$appName} team
TXT;
