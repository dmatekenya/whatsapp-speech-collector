<?php
declare(strict_types=1);
// Legacy URL compatibility. Actual module is integrated into the dashboard router.
header('Cache-Control: no-store');
header('Location: /index.php?page=text_review', true, 302);
exit;
