-- Rows the page crawl and the upgrade check need, written for the schema of
-- Thold 1.8.x. Ids are taken from the device the Cacti installer creates, so
-- nothing here depends on a particular template numbering.
INSERT INTO plugin_notification_lists (id, name, enabled, description, emails, bcc_emails)
VALUES (1, 'Release gate list', 'on', 'Created by the release gate', 'gate@example.invalid', '');

-- A percentage threshold with an alert and a warning HRULE colour on the Load
-- Average graph of the installer's device.
INSERT INTO thold_template (id, hash, name, suggested_name, data_template_id, data_template_hash, data_template_name,
	data_source_id, data_source_name, data_source_friendly, thold_enabled, thold_type, data_type, percent_ds,
	thold_hi, thold_warning_hi, thold_hrule_alert, thold_hrule_warning)
SELECT 1, '0123456789abcdef0123456789abcdef', 'Release gate percentage', 'Release gate percentage',
	dt.id, dt.hash, dt.name, r.id, r.data_source_name, '1 Minute Average', 'on', 0, 2, 'load_5min',
	'80', '60', 21, 140
FROM data_template_data d
JOIN data_template dt ON dt.id = d.data_template_id
JOIN data_template_rrd r ON r.local_data_id = d.local_data_id AND r.data_source_name = 'load_1min'
WHERE d.local_data_id = 2;

INSERT INTO thold_data (id, name, name_cache, local_data_id, data_template_rrd_id, local_graph_id, graph_template_id,
	data_template_id, data_template_hash, data_source_name, host_id, thold_enabled, thold_type, data_type, percent_ds,
	thold_hi, thold_warning_hi, thold_hrule_alert, thold_hrule_warning, thold_fail_trigger, thold_template_id, template_enabled)
SELECT 1, 'Release gate percentage', 'Local Linux Machine - Load Average [load_1min]', d.local_data_id, r.id, gl.id,
	gl.graph_template_id, dt.id, dt.hash, r.data_source_name, 1, 'on', 0, 2, 'load_5min',
	'80', '60', 21, 140, 1, 1, 'on'
FROM data_template_data d
JOIN data_template dt ON dt.id = d.data_template_id
JOIN data_template_rrd r ON r.local_data_id = d.local_data_id AND r.data_source_name = 'load_1min'
JOIN graph_local gl ON gl.id = 2
WHERE d.local_data_id = 2;
