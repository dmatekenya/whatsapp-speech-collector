<?php
declare(strict_types=1);
/* Legacy standalone client retired: all access uses the main session-protected dashboard. */
header('Cache-Control: no-store');
header('Location: ../index.php?page=prompt_review', true, 302);
exit;
