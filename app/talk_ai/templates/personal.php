<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
/** @var array $_ */
/** @var \OCP\IL10N $l */
?>
<div id="talk-ai-personal" class="section">
	<h2><?php p($l->t('Your own AI sign-in')); ?></h2>
	<p class="settings-hint"><?php p($l->t('Sign in with your own subscription: the bot then answers your questions with your account, and so do API keys bound to you. Nobody else\'s questions use it. Your sign-in stays on this server; signing out removes it.')); ?></p>
	<div id="talk-ai-personal-engines" aria-live="polite"><p><?php p($l->t('Loading …')); ?></p></div>
</div>
