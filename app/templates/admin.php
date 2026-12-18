<?php
declare(strict_types=1);
/**
 * @copyright (c) 2021 Azul <azul@riseup.net>
 *
 * @author Azul <azul@riseup.net>
 *
 * This file is licensed under the Affero General Public License version 3 or
 * later. See the COPYING file.
 */
	/** @var array $_ */ ?>
<div id="allinone" class="section">
	<h2><?php p($l->t('Nextcloud All-in-One'));?></h2><br/>
	<a href="<?php p($_['AIOLoginUrl']);?>" class="button" target="_blank"><?php p($l->t('Open Nextcloud AIO Interface ↗'));?></a><br><br>
	<p><a href="https://github.com/nextcloud/all-in-one#how-to-easily-log-in-to-the-aio-interface"><?php p($l->t('Click here for more infos on this feature (e.g. also on how to change the link in the button)'));?></a></p>
</div>
