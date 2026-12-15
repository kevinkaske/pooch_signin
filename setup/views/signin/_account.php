<?php
//For your account page. In its action:  $this->values['signin'] = $this->signinAccount($userId);
//and in its view:                       includePartial('signin/_account');
$signin = $view_data['signin'];
?>
<h2>Ways to sign in</h2>
<ul>
	<?php foreach ($signin['sign_ins'] as $sign_in) { ?>
		<li>
			<?php echo h($sign_in['label']); ?><?php if ($sign_in['email'] !== null) { ?> (<?php echo h($sign_in['email']); ?>)<?php } ?>
			<?php if ($signin['can_remove']) { ?>
				<form method="post" action="<?php echo h(basePath()); ?>/signin/remove" style="display:inline">
					<?php echo csrfField(); ?>
					<input type="hidden" name="identity" value="<?php echo (int)$sign_in['id']; ?>">
					<button type="submit">Remove</button>
				</form>
			<?php } ?>
		</li>
	<?php } ?>
</ul>
<?php foreach ($signin['can_add'] as $method) { ?>
	<p><a href="<?php echo h($method['url']); ?>">Add <?php echo h($method['label']); ?></a></p>
<?php } ?>
