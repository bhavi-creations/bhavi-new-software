<dl class="client-development-list">
    <?php foreach ($developmentServices as $key => $service): ?>
        <?php
        $details = array_filter([
            CLIENT_WEBSITE_PAGE_TYPES[$service['page_type'] ?? ''] ?? '',
            isset($service['page_count']) ? $service['page_count'] . ($service['page_count'] === 1 ? ' page' : ' pages') : '',
            $service['name'] ?? '',
            CLIENT_APP_PLATFORMS[$service['platform'] ?? ''] ?? '',
        ]);
        ?>
        <div>
            <dt>
                <?= h(CLIENT_DEVELOPMENT_SERVICES[$key]) ?>
                <?php if ($details): ?><small><?= h(implode(' · ', $details)) ?></small><?php endif; ?>
                <?php if (!empty($service['description'])): ?><small><?= nl2br(h($service['description'])) ?></small><?php endif; ?>
            </dt>
            <dd><?= h($service['rate'] === null ? 'Rate not set' : rupees_label($service['rate'])) ?></dd>
        </div>
    <?php endforeach; ?>
</dl>
