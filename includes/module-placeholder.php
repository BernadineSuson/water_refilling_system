<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_role('Owner/Admin');

require __DIR__ . '/header.php';
?>
<section aria-labelledby="module-title">
    <h1 class="page-heading" id="module-title"><?= escape_html($pageTitle) ?></h1>
    <p class="page-description">This section is ready for its management features to be added.</p>
    <div class="welcome-card">
        <p><?= escape_html($pageTitle) ?> functionality has not been implemented yet.</p>
    </div>
</section>
<?php
require __DIR__ . '/footer.php';
