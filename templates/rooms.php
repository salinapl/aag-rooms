<?php snippet('header-rooms') ?>
        <?= css('/media/plugins/salinapl/aag-rooms/fonts/prompt-master/css/fonts.css') ?>
        <?= css('/media/plugins/salinapl/aag-rooms/fonts/Merriweather-Sans-master/fonts.css') ?>
        <?= css('/media/plugins/salinapl/aag-rooms/css/template/aag-rooms.css') ?>
</head>
<h1><?= $page->title() ?></h1>
<ul>
    <?php foreach ($site->page('rooms')->children() as $link): ?>
        <li class="aag-room-id"><a href="<?= $link->pgbutton()->toUrl() ?>">Room: <?= $link->title() ?></a></li>
    <?php endforeach ?>
</ul>