<h1>Sign in</h1>
<?php if ($view_data['methods'] === array()) { ?>
	<p>Sign-in isn't set up yet.</p>
<?php } ?>
<?php foreach ($view_data['methods'] as $method) { ?>
	<?php if ($method['partial'] !== null) { ?>
		<?php includePartial($method['partial']); ?>
	<?php } else { ?>
		<p><a class="signin-method signin-<?php echo h($method['name']); ?>" href="<?php echo h($method['url']); ?>">Continue with <?php echo h($method['label']); ?></a></p>
	<?php } ?>
<?php } ?>
