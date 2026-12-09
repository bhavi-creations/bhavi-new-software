<?php
function extra_meeting_history(int $clientId, bool $showRemarks): void
{
    $columns = $showRemarks ? 'meeting_date,purpose,remarks' : 'meeting_date,purpose';
    $meetings = rows("SELECT $columns FROM client_extra_meetings WHERE client_id=? ORDER BY meeting_date DESC,id DESC", [$clientId]);
    if (!$meetings): ?>
        <p class="muted">No extra meetings recorded.</p>
    <?php return; endif; ?>
    <div class="table-scroll"><table>
        <thead><tr><th>Meeting date</th><th>Purpose</th><?php if ($showRemarks): ?><th>Internal remarks</th><?php endif; ?></tr></thead>
        <tbody>
            <?php foreach ($meetings as $meeting): ?>
                <tr>
                    <td><time datetime="<?= h($meeting['meeting_date']) ?>"><?= h(date('j M Y', strtotime($meeting['meeting_date']))) ?></time></td>
                    <td class="wrap"><?= nl2br(h($meeting['purpose'])) ?></td>
                    <?php if ($showRemarks): ?><td class="wrap"><?= $meeting['remarks'] === '' ? '—' : nl2br(h($meeting['remarks'])) ?></td><?php endif; ?>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php
}
