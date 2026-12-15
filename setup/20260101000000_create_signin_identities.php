<?php
use Phinx\Migration\AbstractMigration;

/**
 * The sign-ins of each user: one row per method and that method's id for the person.
 * Copy into your app's db/migrations folder (rename the timestamp to now), then run
 * vendor/bin/phinx migrate. It needs a users table with a BIGINT UNSIGNED id; change
 * the foreign key if yours differs.
 *
 * method and subject only ever match exactly: an id that differs from another in case,
 * accents or trailing spaces is a different sign-in. (subject is VARBINARY because MySQL's
 * binary collations still ignore trailing spaces.)
 */
final class CreateSigninIdentities extends AbstractMigration
{
	public function up(): void
	{
		$this->execute("CREATE TABLE signin_identities (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
			user_id BIGINT UNSIGNED NOT NULL,
			method VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			subject VARBINARY(255) NOT NULL COMMENT 'The method''s id for the person, compared byte for byte',
			email VARCHAR(320) NULL COMMENT 'Finds accounts only when verified, and only with accounts_by_email or the connect offer',
			email_verified TINYINT(1) NOT NULL DEFAULT 0,
			created_at DATETIME(6) NOT NULL,
			last_used_at DATETIME(6) NULL,
			UNIQUE KEY signin_identities_method_subject (method, subject),
			KEY signin_identities_user (user_id),
			KEY signin_identities_email (email(191)),
			CONSTRAINT signin_identities_user_fk FOREIGN KEY (user_id) REFERENCES users (id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
	}

	public function down(): void
	{
		$this->execute('DROP TABLE signin_identities');
	}
}
