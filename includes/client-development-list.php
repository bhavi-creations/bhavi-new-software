<dl class="client-development-list">
    <?php foreach ($developmentServices as $key => $service): if (!isset(CLIENT_DEVELOPMENT_SERVICES[$key]) || !is_array($service)) continue; ?>
        <?php $typeLabel = function_exists('client_development_type_label') ? client_development_type_label($key, $service) : ''; ?>
        <div>
            <dt>
                <?= h(['website' => 'Website', 'mobile_app' => 'App', 'software' => 'Software'][$key]) ?>
                <?php if ($typeLabel !== ''): ?><small><?= h($typeLabel) ?></small><?php endif; ?>
                <?php if (!empty($service['description'])): ?><small><?= nl2br(h($service['description'])) ?></small><?php endif; ?>
            </dt>
            <dd><?= h(($service['rate'] ?? null) === null ? 'Rate not set' : rupees_label($service['rate'])) ?></dd>
        </div>
    <?php endforeach; ?>
</dl>
