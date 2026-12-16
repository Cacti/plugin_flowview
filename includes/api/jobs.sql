CREATE TABLE IF NOT EXISTS plugin_flowview_api_jobs (
	id CHAR(32) PRIMARY KEY,
	owner_id BIGINT NOT NULL,
	caller TEXT NOT NULL,
	request TEXT NOT NULL,
	status VARCHAR(16) NOT NULL,
	created BIGINT NOT NULL,
	expires BIGINT NOT NULL,
	lease BIGINT NOT NULL DEFAULT 0,
	attempts INT NOT NULL DEFAULT 0,
	error_code VARCHAR(32),
	result MEDIUMTEXT,
	INDEX flowview_api_ready (status, lease, created),
	INDEX flowview_api_expiry (expires)
) ENGINE=InnoDB;
