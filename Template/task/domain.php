<?php $domain = $this->task->domainExpiryModel->kept($task['id']) ?>
<?php if ($domain): ?>
    <?php $days = $domain['expires'] ? (int) floor(($domain['expires'] - time()) / 86400) : null ?>
    <li>
        <strong><?= t('Domain:') ?></strong>
        <span dir="ltr"><?= $this->text->e($domain['domain'] ?: $domain['name']) ?></span>
    </li>
    <?php if ($domain['expires']): ?>
        <li>
            <strong><?= t('Expires:') ?></strong>
            <span><?= $this->dt->date($domain['expires']) ?></span>
            <span class="<?= $days < 30 ? 'task-date-overdue' : '' ?>">(<?= $days < 0 ? t('expired') : ($days === 0 ? t('today') : ($days === 1 ? t('1 day left') : t('%d days left', $days))) ?>)</span>
        </li>
    <?php elseif ($domain['note'] === 'unknown'): ?>
        <li><?= t('Nobody has registered this domain.') ?></li>
    <?php elseif ($domain['note'] === 'unpublished'): ?>
        <li><?= t('Its registry does not publish the expiry date.') ?></li>
    <?php else: ?>
        <li><?= t('Its registry did not answer. The daily job asks again.') ?></li>
    <?php endif ?>
    <?php if ($domain['registrar'] !== ''): ?>
        <li>
            <strong><?= t('Registrar:') ?></strong>
            <span><?= $this->text->e($domain['registrar']) ?></span>
        </li>
    <?php endif ?>
    <?php if ($domain['trouble'] !== ''): ?>
        <li class="task-date-overdue"><?= $domain['trouble'] === 'hold' ? t('On hold: its website and email do not work.') : ($domain['trouble'] === 'redemption' ? t('Lost after it expired. Its owner can still get it back, at a higher price.') : t('Waiting to be deleted. It can no longer be renewed.')) ?></li>
    <?php endif ?>
<?php endif ?>
