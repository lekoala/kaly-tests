<ul>
<?php foreach ($users as $user): ?>
    <li><?= htmlspecialchars($user->name, ENT_QUOTES, 'UTF-8') ?></li>
<?php endforeach; ?>
</ul>
