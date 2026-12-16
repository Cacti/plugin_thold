CREATE TABLE IF NOT EXISTS plugin_thold_api_metrics (
	binding CHAR(64) PRIMARY KEY,
	owner_id BIGINT NOT NULL,
	device_id BIGINT NOT NULL,
	graph_id BIGINT NOT NULL,
	name VARCHAR(160) NOT NULL,
	units VARCHAR(40) NOT NULL,
	period INT NOT NULL,
	definition TEXT NOT NULL,
	state TEXT NOT NULL,
	last_sample BIGINT NOT NULL DEFAULT 0,
	active INT NOT NULL DEFAULT 0,
	list_id BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS plugin_thold_api_samples (
	receipt CHAR(64) PRIMARY KEY,
	binding CHAR(64) NOT NULL,
	digest CHAR(64) NOT NULL,
	event_time BIGINT NOT NULL,
	received BIGINT NOT NULL,
	payload TEXT,
	status VARCHAR(12) NOT NULL,
	transition VARCHAR(20),
	INDEX thold_metric_ready (binding,status,event_time),
	INDEX thold_metric_expiry (status,received)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS plugin_thold_api_dependencies (
	parent_id BIGINT NOT NULL,
	child_id BIGINT NOT NULL,
	PRIMARY KEY (parent_id,child_id)
) ENGINE=InnoDB;
