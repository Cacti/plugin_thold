<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

uses(TestCase::class);

require_once dirname(__DIR__, 2) . '/includes/api.php';
require_once dirname(__DIR__) . '/Fixtures/mcp-contract.php';

beforeEach(function () {
	$this->old                                = $GLOBALS['local_db_cnn_id'] ?? null;
	$this->poller                             = $GLOBALS['config']['poller_id'] ?? 1;
	$GLOBALS['config']['poller_id']           = 1;
	$this->db                                 = $db = $GLOBALS['local_db_cnn_id'] = class_exists(PDO\Sqlite::class)
		? new PDO\Sqlite('sqlite::memory:')
		: new PDO('sqlite::memory:');
	CactiStubs::$configOptions['auth_method'] = 1;
	CactiStubs::$allowedGraphs                = [5];
	CactiStubs::willAlwaysReturn('db_fetch_cell_prepared',1);
	CactiStubs::willAlwaysReturn('is_realm_allowed',true);
	$this->c                                    = ['source'=>'cli', 'user_id'=>25];
	$this->m                                    = ['device_id'=>42, 'provider'=>'syslog', 'metric'=>'critical', 'interval'=>60, 'units'=>'messages'];
	$this->def                                  = ['thold_hi'=>90, 'trigger'=>2, 'warning_trigger'=>2, 'repeat_alert'=>3];
	$this->grants                               = $GLOBALS['config']['thold_metric_bindings'] ?? null;
	$GLOBALS['config']['thold_metric_bindings'] = [
		7 => $this->m + ['enabled' => true, 'user_id' => 25, 'definition' => $this->def, 'notification_list_id' => 8, 'revision' => 1]
	];

	CactiStubs::willAlwaysReturn('api_plugin_is_enabled', true);
	CactiStubs::$configOptions['thold_notification_queue'] = 'on';
	CactiStubs::$configOptions['thold_log_storage']        = '1';
	require_once __DIR__ . '/../Fixtures/threshold-sqlite.php';
	thold_test_sqlite_metrics($db);
	$db->exec("CREATE TABLE host(id INT,poller_id INT,hostname TEXT DEFAULT 'sample.test',deleted TEXT DEFAULT '',disabled TEXT DEFAULT '');
		INSERT INTO host(id,poller_id) VALUES(42,1);
		CREATE TABLE user_auth(id INT,enabled TEXT);
		INSERT INTO user_auth VALUES(25,'on');
		CREATE TABLE graph_templates(id INT);
		CREATE TABLE graph_templates_graph(local_graph_id INT);
		INSERT INTO graph_templates_graph VALUES(5),(7);
		CREATE TABLE data_template_data(local_data_id INT,rrd_step INT);
		INSERT INTO data_template_data VALUES(51,60);
		CREATE TABLE graph_local(id INT,host_id INT,graph_template_id INT);
		INSERT INTO graph_local VALUES(5,42,8),(7,42,8);
		CREATE TABLE graph_templates_item(local_graph_id INT,task_item_id INT);
		INSERT INTO graph_templates_item VALUES (5,90);
		CREATE TABLE data_template_rrd(id INT,local_data_id INT,data_source_name TEXT);
		INSERT INTO data_template_rrd VALUES(90,51,'traffic_in');
		CREATE TABLE data_local(id INT,host_id INT,data_template_id INT);
		INSERT INTO data_local VALUES(51,42,17);
		CREATE TABLE thold_data(id INTEGER PRIMARY KEY,local_graph_id INT,host_id INT,local_data_id INT,data_template_rrd_id INT,
			data_template_id INT,data_source_name TEXT,graph_template_id INT,name TEXT,name_cache TEXT,thold_template_id INT DEFAULT 0,
			template_enabled TEXT,thold_type INT,thold_enabled TEXT,thold_per_enabled TEXT,thold_hi TEXT,thold_low TEXT,
			thold_warning_hi TEXT,thold_warning_low TEXT,thold_fail_trigger INT,thold_warning_fail_trigger INT,repeat_alert INT,
			thold_alert INT DEFAULT 0,bl_alert INT DEFAULT 0,thold_fail_count INT,thold_warning_fail_count INT,bl_fail_count INT,
			acknowledgment TEXT DEFAULT 'on',reset_ack TEXT DEFAULT 'on',lastchanged TEXT,lasttime TEXT,lastread TEXT,
			prev_thold_alert INT,notify_alert INT DEFAULT 8,notify_warning INT,
			data_type INT DEFAULT 0,cdef INT DEFAULT 0,bl_type INT DEFAULT 0,bl_fail_trigger INT,bl_pct_down TEXT,bl_pct_up TEXT,bl_cf TEXT,
			time_hi TEXT,time_low TEXT,time_warning_hi TEXT,time_warning_low TEXT,time_fail_trigger INT,time_fail_length INT,
			time_warning_fail_trigger INT,time_warning_fail_length INT);
		CREATE TABLE thold_template (id INT, data_template_id INT,data_source_name TEXT,thold_type INT,thold_hi TEXT,thold_low TEXT,
			thold_warning_hi TEXT,thold_warning_low TEXT,thold_fail_trigger INT,thold_warning_fail_trigger INT,repeat_alert INT);
		INSERT INTO thold_template VALUES (4,17,'traffic_in',0,'120','5','100','10',3,3,4);
		ALTER TABLE thold_template ADD time_hi TEXT;
		ALTER TABLE thold_template ADD time_low TEXT;
		ALTER TABLE thold_template ADD time_warning_hi TEXT;
		ALTER TABLE thold_template ADD time_warning_low TEXT;
		ALTER TABLE thold_template ADD time_warning_fail_length INT;
		ALTER TABLE thold_template ADD time_fail_length INT;
		ALTER TABLE thold_template ADD time_warning_fail_trigger INT;
		ALTER TABLE thold_template ADD time_fail_trigger INT;
		ALTER TABLE thold_template ADD bl_type INT;
		ALTER TABLE thold_template ADD bl_pct_up TEXT;
		ALTER TABLE thold_template ADD bl_pct_down TEXT;
		ALTER TABLE thold_template ADD bl_cf TEXT;
		ALTER TABLE thold_template ADD bl_fail_trigger INT;
		ALTER TABLE thold_template ADD notify_templated TEXT;
		ALTER TABLE thold_template ADD notify_alert INT;
		ALTER TABLE thold_template ADD notify_warning INT;
		CREATE TABLE plugin_thold_log (id INTEGER PRIMARY KEY,time INT,host_id INT,local_graph_id INT,threshold_id INT,
			threshold_value TEXT,current TEXT,status INT,type INT,description TEXT);
		CREATE TABLE plugin_notification_lists(id INT,enabled TEXT,emails TEXT,bcc_emails TEXT);
		INSERT INTO plugin_notification_lists VALUES (8,'on','test@example.org','');
		CREATE TABLE notification_queue (id INTEGER PRIMARY KEY,host_id INT DEFAULT 42,object_id INT DEFAULT 1,
			object_name TEXT,hostname TEXT,delay_start TEXT,delay_end TEXT,event_time TEXT,event_processed_time TEXT,topic TEXT DEFAULT 'thold_mail',notification_list_id INT,event_data TEXT,
			process_id INT DEFAULT 0,attempt_count INT DEFAULT 0,next_attempt TEXT,event_processed INT DEFAULT 0,error_code INT DEFAULT 0)");
	$this->create = static function () use ($db): int {
		$db->exec("INSERT INTO thold_data (host_id,local_graph_id,local_data_id,name,name_cache,data_template_id,data_source_name,thold_hi,
			thold_low,thold_type,thold_enabled,thold_per_enabled,lastchanged) VALUES(42,5,51,'traffic','traffic',17,'traffic_in','90','2',0,'on','on',CURRENT_TIMESTAMP)");

		return (int) $db->lastInsertId();
	};
});

afterEach(function () {
	if ($this->grants === null) {
		unset($GLOBALS['config']['thold_metric_bindings']);
	} else {
		$GLOBALS['config']['thold_metric_bindings'] = $this->grants;
	}
	$GLOBALS['local_db_cnn_id']     = $this->old;
	$GLOBALS['config']['poller_id'] = $this->poller;
});

it('checks the graph and poller for threshold lookup and validation',function () {
	$c  = $this->c;
	$id = ($this->create)();
	TholdThresholdApi::validate(['thold_hi' => 95]);
	expect(TholdThresholdApi::find($c,'device',42,0,1)[0]['id'])->toBe($id)
		->and(TholdThresholdApi::find($c,'data_source',51))->toHaveCount(1)
		->and(TholdThresholdApi::find($c + ['poller_id'=>2],'graph',5))->toBe([])
		->and(TholdStateApi::get($c,$id)['active'])->toBeFalse()
		->and(fn () =>TholdThresholdApi::find($c,'unsupported',5))->toThrow(InvalidArgumentException::class)
		->and(fn () =>TholdStateApi::get($c + ['poller_id'=>2],$id))->toThrow(RuntimeException::class,'NOT_FOUND');

	foreach ([['bad'=>1], ['thold_hi'=>'U'], ['repeat_alert'=>-1], ['thold_hi'=>1, 'thold_low'=>2]] as $bad) {
		expect(fn () =>TholdThresholdApi::validate($bad))->toThrow(InvalidArgumentException::class);
	}
	CactiStubs::$allowedGraphs = [];
	expect(fn () =>TholdStateApi::get($c,$id))->toThrow(RuntimeException::class,'NOT_FOUND');
	CactiStubs::$configOptions['auth_method'] = 0;
	expect(fn () =>TholdStateApi::get($c,$id))->toThrow(RuntimeException::class,'FORBIDDEN');
});

it('previews linked limits and distinguishes local overrides without applying configuration', function () {
	$c = $this->c;
	$a = ($this->create)();
	$b = ($this->create)();
	$this->db->exec("UPDATE thold_data SET thold_template_id=4; UPDATE thold_data SET template_enabled='on' WHERE id=1");
	$before = $this->db->query('SELECT total_changes()')->fetchColumn();

	expect(fn () => TholdTemplateApi::preview($c, $a, 3))->toThrow(RuntimeException::class, 'NOT_FOUND')
		->and(TholdTemplateApi::preview($c, $a, 4)['linked'])->toBeTrue()
		->and(TholdTemplateApi::preview($c, $a, 4)['changes']['thold_hi'])->toBe(['current' => '90', 'template' => '120'])
		->and(TholdTemplateApi::preview($c, $b, 4)['linked'])->toBeFalse()
		->and($this->db->query('SELECT thold_hi FROM thold_data ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))->toBe(['90', '90'])
		->and($this->db->query('SELECT total_changes()')->fetchColumn())->toBe($before);
});

it('records actor and episode and rejects an acknowledgment after recovery and rebreach',function () {
	$c  = $this->c;
	$id = ($this->create)();
	($this->create)();
	$this->db->exec("UPDATE thold_data SET thold_alert=2,lastchanged='2025-01-01 00:00:00' WHERE id=1;
		INSERT INTO plugin_thold_api_dependencies VALUES(1,2)");
	$state = TholdStateApi::get($c,$id);
	$act   = fn ($action) =>TholdAcknowledgmentApi::change($c,$id,$state['episode'],$action,'tested');
	expect(TholdDependencyApi::describe($c,2)['suppressed'])->toBeTrue()
		->and(TholdDependencyApi::describe($c,1)['children'])->toBe([2])
		->and($act('acknowledge'))->toBe(1)->and($act('resume'))->toBe(2)->and($act('suspend'))->toBe(3)
		->and(fn () =>$act('bad'))->toThrow(InvalidArgumentException::class)
		->and(TholdEventApi::history($c,1,0,time() + 1,3,1)[0]['description'])->toContain('resume by user 25')
		->and(fn () =>TholdEventApi::history($c,1,0,0))->toThrow(InvalidArgumentException::class);
	$this->db->exec("UPDATE thold_data SET lastchanged='2025-01-01 00:00:01',acknowledgment='on' WHERE id=1");
	expect(fn () =>$act('acknowledge'))->toThrow(RuntimeException::class,'STALE_EVENT');
	$this->db->exec("UPDATE thold_data SET lastchanged='2025-01-01 00:00:00' WHERE id=1;
		CREATE TRIGGER raced BEFORE UPDATE ON thold_data BEGIN SELECT RAISE(IGNORE); END");
	expect(fn () =>$act('acknowledge'))->toThrow(RuntimeException::class,'STALE_EVENT');
});

it('counts each queue record exactly once without claiming or rewriting it',function () {
	($this->create)();
	$this->db->exec('INSERT INTO notification_queue(process_id,attempt_count,event_processed,error_code)
		VALUES(0,0,0,0),(7,1,0,2),(0,2,0,1),(3,2,1,2),(0,1,1,0)');
	$before = $this->db->query('SELECT total_changes()')->fetchColumn();
	expect(TholdNotificationApi::counts($this->c + ['poller_id'=>1]))->toBe(['pending'=>1, 'claimed'=>1, 'retrying'=>1, 'failed'=>1, 'completed'=>1])
		->and(TholdNotificationApi::attempts($this->c,1)['attempts'])->toHaveCount(5)
		->and($this->db->query('SELECT total_changes()')->fetchColumn())->toBe($before);
});

it('computes percentage bounds and rejects insufficient samples',function () {
	$history   = [['timestamp'=>100, 'value'=>-20], ['timestamp'=>101, 'value'=>-10], ['timestamp'=>102, 'value'=>null]];
	$calculate = fn ($n) =>TholdBaselineApi::calculate($this->c,$history,100,103,$n,10,20);
	expect($calculate(2)['thold_low'])->toBe(-16.5)->and($calculate(2)['thold_hi'])->toBe(-12.0)
		->and($calculate(3)['status'])->toBe('insufficient_history')
		->and(fn () =>$calculate(0))->toThrow(InvalidArgumentException::class);
});

it('evaluates ordered plugin samples once and queues both live transitions',function () {
	$c      = $this->c;
	$m      = $this->m;
	$key    = TholdSampleApi::register($c,$m,$this->def,8);
	$now    = time();
	$sample = fn ($i,$value) =>$m + ['timestamp'=>$now - 300 + $i, 'sample_id'=>"item-$i", 'value'=>$value];
	$a      = $sample(1,99);
	$batch  = TholdSampleApi::batch($c,[$sample(4,50), $a, $sample(2,94), $sample(3,null)]);
	expect(TholdSampleApi::submit($c,$a))->toBe($batch[1])
		->and(fn () =>TholdSampleApi::submit($c,$sample(1,88)))->toThrow(RuntimeException::class,'SAMPLE_CONFLICT')
		->and(fn () =>TholdSampleApi::submit(['user_id'=>26] + $c,$a))->toThrow(RuntimeException::class,'NOT_FOUND')
		->and(array_column(TholdSampleApi::process($c,$key),'transition'))->toBe(['breached', 'recovered'])
		->and(TholdSampleApi::process($c,$key))->toBe([])
		->and(TholdSampleApi::submit($c,$a)['status'])->toBe('done')
		->and(TholdNotificationApi::counts($c)['pending'])->toBe(2);
	TholdSampleApi::submit($c,$sample(0,1));
	TholdSampleApi::process($c,$key);
	expect(TholdSampleApi::submit($c,$sample(0,1))['status'])->toBe('late')
		->and(TholdSampleApi::submit($c,$sample(3,null))['status'])->toBe('missing');
	$this->db->exec('UPDATE plugin_thold_metric_sample SET received=1,completed=1;
		UPDATE notification_queue SET event_processed=1; UPDATE plugin_thold_metric_event SET event_time=1');
	TholdSampleApi::submit($c,$sample(5,40));
	expect(TholdSampleApi::prune($c,$key))->toBe(5)
		->and($this->db->query('SELECT status FROM plugin_thold_metric_sample')->fetchColumn())->toBe('pending');
});

it('rolls back an unrouteable delivery and validates metric ownership and payloads',function () {
	$c                                                                     = $this->c;
	$m                                                                     = $this->m;
	$GLOBALS['config']['thold_metric_bindings'][7]['graph_id']             = 5;
	$GLOBALS['config']['thold_metric_bindings'][7]['notification_list_id'] = 99;
	$register                                                              = fn ($extra, $list = 8) => TholdSampleApi::register($c, $extra + $m, $this->def, $list);

	foreach ([['provider'=>'bad name'], ['dimensions'=>[1]], ['device_id'=>-1], ['units'=>''], ['interval'=>0]] as $bad) {
		expect(fn () =>$register($bad))->toThrow(InvalidArgumentException::class);
	}
	CactiStubs::$allowedGraphs = [5, 6];
	expect(fn () =>$register(['graph_id'=>7]))->toThrow(RuntimeException::class,'NOT_FOUND')
		->and(fn () =>$register(['graph_id'=>6]))->toThrow(RuntimeException::class,'NOT_FOUND')
		->and(fn () =>TholdSampleApi::batch($c,[]))->toThrow(InvalidArgumentException::class);
	expect(fn () => $register(['graph_id' => 5], 99))->toThrow(RuntimeException::class, 'NOT_FOUND');
	$GLOBALS['config']['thold_metric_bindings'][7]['notification_list_id'] = 8;
	$key                                                                   = $register(['graph_id'=>5]);
	$this->db->exec("UPDATE plugin_notification_lists SET enabled='' WHERE id=8");
	$record = $m + ['timestamp'=>time() - 2, 'sample_id'=>'s1', 'value'=>95];
	expect(fn () =>TholdSampleApi::batch($c,[$record, $m]))->toThrow(InvalidArgumentException::class)
		->and($this->db->query('SELECT COUNT(*) FROM plugin_thold_metric_sample')->fetchColumn())->toBe(0);
	TholdSampleApi::batch($c,[$record, ['timestamp'=>time() - 1, 'sample_id'=>'s2'] + $record]);
	expect(fn () =>TholdSampleApi::process($c,$key))->toThrow(RuntimeException::class,'UNAVAILABLE')
		->and(fn () =>TholdSampleApi::process($c,$key,0))->toThrow(InvalidArgumentException::class)
		->and($this->db->query("SELECT COUNT(*) FROM plugin_thold_metric_sample WHERE status='pending'")->fetchColumn())->toBe(2);
});

it('drains the other bindings when the oldest one cannot be delivered',function () {
	$c = $this->c;
	$m = $this->m;
	$this->db->exec("INSERT INTO plugin_notification_lists VALUES (9,'on','',''),(10,'on','','bcc@example.org')");
	$keys = [];

	foreach ([9, 10] as $list) {
		$metric                                            = ['metric'=>"list_$list"] + $m;
		$GLOBALS['config']['thold_metric_bindings'][$list] = $metric + ['notification_list_id' => $list] + $GLOBALS['config']['thold_metric_bindings'][7];
		$keys[$list]                                       = TholdSampleApi::register($c,$metric,$this->def,$list);
		$record                                            = $metric + ['value'=>95];
		TholdSampleApi::batch($c,[$record + ['timestamp'=>time() - 2, 'sample_id'=>'s1'], $record + ['timestamp'=>time() - 1, 'sample_id'=>'s2']]);
		$this->db->exec('UPDATE plugin_thold_metric_sample SET received=received-10');
	}

	$results = TholdSampleApi::drain($c);
	expect(array_keys($results))->toBe([$keys[9], $keys[10]])
		->and($results[$keys[9]])->toBe(['error'=>'UNAVAILABLE'])
		->and(array_column($results[$keys[10]],'transition'))->toBe(['breached'])
		->and(json_decode($this->db->query('SELECT event_data FROM notification_queue')->fetchColumn(),true)['bcc'])->toBe('bcc@example.org');
});

it('refuses an account that is disabled in Cacti',function () {
	CactiStubs::willReturnFor('db_fetch_cell_prepared','user_auth','');
	expect(fn () =>TholdSampleApi::drain($this->c))->toThrow(RuntimeException::class,'FORBIDDEN')
		->and(fn () =>TholdThresholdApi::get($this->c,1))->toThrow(RuntimeException::class,'FORBIDDEN');
});

it('normalizes connection failures and refuses nested transactions',function () {
	$this->db->beginTransaction();
	expect(fn () =>thold_api_transaction(fn () =>null))->toThrow(RuntimeException::class,'UNAVAILABLE');
	$this->db->rollBack();
	expect(fn () =>thold_api_rows('SELECT * FROM missing'))->toThrow(RuntimeException::class,'UNAVAILABLE');
	$this->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_SILENT);
	expect(fn () =>thold_api_rows('SELECT * FROM missing'))->toThrow(RuntimeException::class,'UNAVAILABLE');
	$GLOBALS['local_db_cnn_id'] = null;
	expect(fn () =>thold_api_rows('SELECT 1'))->toThrow(RuntimeException::class,'UNAVAILABLE');
});

it('uses rolling timestamp windows without recovering a breach on missing input',function () {
	$def = ['mode'             => 'time', 'step'=>60, 'time_fail_length'=>3, 'time_fail_trigger'=>2, 'repeat_alert'=>3,
		'time_warning_fail_length'=> 3, 'time_warning_fail_trigger'=>2, 'time_hi'=>90, 'time_warning_hi'=>80];
	$samples = [];

	foreach ([95, 55, 95, null, 83, 55, 95] as $i=>$value) {
		$samples[] = ['timestamp'=>100 + $i * 60, 'value'=>$value];
	}
	$history = TholdSimulationApi::replay($this->c,$def,[],$samples);
	expect($history[2]['triggered'])->toBeTrue()->and($history[3]['state'])->toBe($history[2]['state'])
		->and($history[4]['level'])->toBe('warning')->and($history[6]['triggered'])->toBeFalse()
		->and(fn () =>TholdEvaluationApi::evaluate($this->c,$def,[],[]))->toThrow(InvalidArgumentException::class)
		->and(fn () =>TholdEvaluationApi::evaluate($this->c,['step'=>0] + $def,[],$samples[0]))->toThrow(InvalidArgumentException::class)
		->and(fn () =>TholdEvaluationApi::evaluate($this->c,['time_low'=>[]] + $def,[],$samples[0]))->toThrow(InvalidArgumentException::class);
});

it('drains pending bindings, publishes failures once per change and scopes device history',function () {
	$c  = $this->c;
	$id = ($this->create)();
	$this->db->exec('UPDATE thold_data SET thold_alert=2;
		INSERT INTO notification_queue (event_processed,error_code) VALUES(1,1)');
	$state = TholdStateApi::get($c,$id);
	TholdAcknowledgmentApi::change($c,$id,$state['episode'],'acknowledge','note');
	expect(TholdEventApi::byDevice($c,42,0,time() + 1,0,1))->toHaveCount(1)
		->and(fn () =>TholdEventApi::byDevice($c,42,0,0))->toThrow(InvalidArgumentException::class);
	$previous = TholdNotificationApi::publishFailures($c,$id,[]);
	$before   = count(CactiStubs::callsTo('api_plugin_hook_function'));
	expect(TholdNotificationApi::publishFailures($c,$id,$previous))->toBe([1])
		->and(CactiStubs::callsTo('api_plugin_hook_function'))->toHaveCount($before);
	$GLOBALS['config']['thold_metric_bindings'][7]['notification_list_id'] = 0;
	$key                                                                   = TholdSampleApi::register($c,$this->m,$this->def);
	$reading                                                               = ['value'=>99, 'timestamp'=>time()];
	TholdSampleApi::submit($c,$this->m + $reading + ['sample_id'=>'worker1']);
	expect(fn () => TholdSampleApi::drain(['source' => 'web'] + $c))->toThrow(RuntimeException::class, 'FORBIDDEN');
	expect(TholdSampleApi::drain($c))->toBe([$key=>[]])->and(TholdSampleApi::drain($c))->toBe([])
		->and(TholdEvaluationApi::evaluate($c,['definition'=>$this->def],['state'=>['thold_alert'=>0, 'thold_fail_count'=>0, 'thold_warning_fail_count'=>0]],$reading)['level'])->toBe('alert');
});

it('loads effective baseline and time definitions and previews the correct linked limits', function () {
	$id = ($this->create)();
	$this->db->exec("UPDATE thold_data SET thold_type=1,bl_type=0,bl_cf='AVG',bl_pct_up=5,bl_pct_down=10,bl_fail_trigger=1,
		bl_fail_count=3,bl_alert=2,thold_template_id=4,template_enabled='on',repeat_alert=4;
		UPDATE thold_template SET bl_fail_trigger=3,thold_type=1");
	$baseline = TholdThresholdApi::get($this->c, $id);
	expect($baseline['definition']['type'])->toBe('baseline')
		->and($baseline['state']['thold_fail_count'])->toBe(3)
		->and(TholdTemplateApi::preview($this->c, $id)['changes']['trigger'])->toBe(['current' => 1, 'template' => 3]);

	$this->db->exec("UPDATE thold_data SET thold_type=2,thold_alert=2,thold_fail_count=1,time_hi='90',time_fail_length=4,
		time_warning_fail_length=3,time_fail_trigger=2,time_warning_fail_trigger=2;
		UPDATE thold_template SET time_fail_trigger=3,time_warning_fail_trigger=2,time_fail_length=10,thold_type=2");
	$time = time() - 60;
	$this->db->exec("INSERT INTO plugin_thold_log (time,host_id,local_graph_id,threshold_id,status) VALUES($time,42,5,1,1)");
	$window   = TholdThresholdApi::get($this->c, $id);
	$decision = TholdEvaluationApi::evaluate($this->c, $window, TholdStateApi::get($this->c, $id), ['timestamp' => $time + 60, 'value' => 99]);
	expect($window['definition']['type'])->toBe('time')->and($window['state']['events'])->toBe([['time' => $time, 'status' => 1]])
		->and($decision['triggered'])->toBeTrue()
		->and(TholdTemplateApi::preview($this->c, $id)['changes']['window'])->toBe(['current' => 4, 'template' => 10]);

	$this->db->exec("WITH RECURSIVE t(x) AS (SELECT 1 UNION ALL SELECT x+1 FROM t WHERE x<1000)
		INSERT INTO plugin_thold_log(time,host_id,local_graph_id,threshold_id,status) SELECT $time,42,5,1,1 FROM t");
	expect(fn () => TholdThresholdApi::get($this->c, $id))->toThrow(RuntimeException::class, 'UNAVAILABLE');
});

it('restricts attempts, dependencies and acknowledgments to visible graphs and current collector grants', function () {
	$id = ($this->create)();
	$this->db->exec("UPDATE thold_data SET thold_alert=2,reset_ack='';
		INSERT INTO notification_queue(process_id,attempt_count,event_processed,error_code) VALUES(0,1,0,0)");
	$states = TholdNotificationApi::get($this->c, $id);
	expect($states['attempts'])->toBe(1)->and($states['counts']['retrying'])->toBe(1)
		->and(TholdTemplateApi::preview($this->c, $id)['template_id'])->toBeNull()
		->and(TholdDependencyApi::describe($this->c + ['poller_id' => 1], $id)['parents'])->toBe([])
		->and(fn () => TholdAcknowledgmentApi::apply($this->c, $id, 1, 'bearer', 'resume'))->toThrow(RuntimeException::class, 'FORBIDDEN')
		->and(fn () => TholdAcknowledgmentApi::apply($this->c + ['poller_id' => 2], $id, 1, 'denied'))->toThrow(RuntimeException::class, 'NOT_FOUND');
	$this->db->exec("UPDATE thold_data SET thold_template_id=999; UPDATE host SET disabled='on'");
	CactiStubs::willAlwaysReturn('read_user_setting', 'on');
	expect(TholdThresholdApi::find($this->c, 'device', 42))->toBe([])
		->and(fn () => TholdTemplateApi::preview($this->c, $id))->toThrow(RuntimeException::class, 'NOT_FOUND');
});

it('checks metric ownership, collector and current grants on registration and subsequent reads', function () {
	$grants              = &$GLOBALS['config']['thold_metric_bindings'];
	$grant               = $grants[7];
	$grant['dimensions'] = ['instance' => 'main'];
	$grants[7]           = $grant;
	expect(fn () => TholdSampleApi::get($this->c, 7))->toThrow(RuntimeException::class, 'NOT_FOUND')
		->and(fn () => TholdSampleApi::register($this->c, $this->m + ['dimensions' => $grant['dimensions']], $this->def, 9))
		->toThrow(RuntimeException::class, 'FORBIDDEN')
		->and(TholdSampleApi::register($this->c, 7))->toBe(7)
		->and(TholdSampleApi::get($this->c, 7)['metadata']['dimensions'])->toBe($grant['dimensions'])
		->and(fn () => TholdSampleApi::get($this->c + ['poller_id' => 2], 7))->toThrow(RuntimeException::class, 'NOT_FOUND')
		->and(fn () => TholdSampleApi::register($this->c, 8))->toThrow(RuntimeException::class, 'FORBIDDEN')
		->and(fn () => TholdSampleApi::prune($this->c, 99))->toThrow(RuntimeException::class, 'FORBIDDEN');

	foreach ([['interval' => 0], ['revision' => 2], ['metric' => 'not a metric'], ['dimensions' => [3]]] as $change) {
		$grants[7] = $change + $grant;
		expect(fn () => TholdSampleApi::get($this->c, 7))->toThrow(RuntimeException::class, 'UNAVAILABLE');
	}

	$grants[7] = $grant;
	$grants[9] = ['provider' => 'flowview'] + $grant;
	expect(fn () => TholdSampleApi::get($this->c, 7))->toThrow(RuntimeException::class, 'FORBIDDEN');

	unset($grants[9]);
	CactiStubs::willAlwaysReturn('api_plugin_is_enabled', false);
	expect(fn () => TholdSampleApi::get($this->c, 7))->toThrow(RuntimeException::class, 'FORBIDDEN');

	CactiStubs::willAlwaysReturn('api_plugin_is_enabled', true);
	$this->db->exec("UPDATE plugin_thold_metric_binding SET state='incomplete'");
	expect(fn () => TholdSampleApi::get($this->c, 7))->toThrow(RuntimeException::class, 'UNAVAILABLE');
});

it('processes due work only for the active collector and fails closed on engine or revision changes', function () {
	$sample = ['binding_id' => 7, 'provider' => 'syslog', 'timestamp' => time() - 1, 'value' => 99, 'sample_id' => 'valid'];
	expect(fn () => TholdSampleApi::submit($this->c, $sample))->toThrow(RuntimeException::class, 'NOT_FOUND');
	TholdSampleApi::register($this->c, 7);
	$receipt = TholdSampleApi::submit($this->c, $sample);
	TholdSampleApi::poll(2);
	expect(TholdSampleApi::get($this->c, 7)['timestamp'])->toBeNull()
		->and(TholdSampleApi::submit($this->c, $sample))->toBe($receipt);

	$this->db->exec('UPDATE plugin_thold_metric_sample SET revision=3');
	expect(fn () => TholdSampleApi::process($this->c, 7))->toThrow(RuntimeException::class, 'UNAVAILABLE');
	TholdSampleApi::poll(1);
	expect(CactiStubs::$log)->not->toBeEmpty();
	$this->db->exec('UPDATE plugin_thold_metric_sample SET revision=1');
	TholdSampleApi::poll(1);
	expect(TholdSampleApi::get($this->c, 7)['timestamp'])->toBe($sample['timestamp']);

	CactiStubs::$configOptions['thold_log_storage'] = '-1';
	expect(TholdSampleApi::prune($this->c, 7))->toBe(0);
	$this->db->exec("UPDATE information_schema.TABLES SET ENGINE='MyISAM' WHERE TABLE_NAME='notification_queue'");
	expect(fn () => TholdSampleApi::process($this->c, 7))->toThrow(RuntimeException::class, 'UNAVAILABLE');
	TholdSampleApi::poll(1);
	expect(CactiStubs::$log)->toHaveCount(2);

	$GLOBALS['config']['thold_metric_bindings'][7]['enabled'] = false;
	TholdSampleApi::poll(1);
	unset($GLOBALS['config']['thold_metric_bindings']);
	TholdSampleApi::poll(1);
	expect(CactiStubs::$log)->toHaveCount(2);
});

it('bounds provider batches, detects conflicting keys and rejects attempts to redirect delivery', function () {
	$sample = ['binding_id' => 7, 'provider' => 'syslog', 'timestamp' => time() - 1, 'value' => 99, 'sample_id' => 'first'];
	TholdSampleApi::register($this->c, 7);
	expect(fn () => TholdSampleApi::batch($this->c, [$sample, ['value' => 0] + $sample]))->toThrow(RuntimeException::class, 'SAMPLE_CONFLICT')
		->and(fn () => TholdSampleApi::submit($this->c, ['timestamp' => 1] + $sample))->toThrow(RuntimeException::class, 'EXPIRED')
		->and(fn () => TholdSampleApi::process(['source' => 'web'] + $this->c, 7))->toThrow(RuntimeException::class, 'FORBIDDEN')
		->and(fn () => TholdSampleApi::submit($this->c, ['binding_id' => '7'] + $sample))->toThrow(InvalidArgumentException::class)
		->and(fn () => TholdSampleApi::submit($this->c, $this->m + ['route' => 99]))->toThrow(InvalidArgumentException::class)
		->and(fn () => TholdSampleApi::submit($this->c, ['interval' => 12] + $this->m))->toThrow(InvalidArgumentException::class);

	$grant                                      = $GLOBALS['config']['thold_metric_bindings'][7];
	$GLOBALS['config']['thold_metric_bindings'] = array_fill(1, 33, $grant);
	expect(fn () => TholdSampleApi::register($this->c, 7))->toThrow(RuntimeException::class, 'UNAVAILABLE')
		->and(fn () => TholdSampleApi::register($this->c, $this->m))->toThrow(RuntimeException::class, 'UNAVAILABLE');
});

it('accepts provider samples with typed dimensions and replays the same receipt', function ($provider, $metric, $units, $dimensions) {
	$time     = intdiv(time(), 60) * 60;
	$identity = compact('provider', 'metric', 'units') + ['device_id' => 42, 'interval' => 60];

	if ($dimensions) {
		$identity['dimensions'] = $dimensions;
	}

	$grant  = &$GLOBALS['config']['thold_metric_bindings'][7];
	$grant  = $identity + $grant;
	$id     = TholdSampleApi::register($this->c, $identity, $this->def, 8);
	$sample = $identity + [
		'timestamp' => $time, 'value' => 0,
		'sample_id' => $provider === 'syslog' ? "syslog:1:42:$metric:$time" : str_repeat('b', 64)
	];
	$receipt = TholdSampleApi::submit($this->c, $sample);
	expect($id)->toBe(7)
		->and(TholdSampleApi::submit($this->c, $sample))->toBe($receipt)
		->and(TholdSampleApi::process($this->c, $id))->toBe([])
		->and(TholdSampleApi::submit($this->c, $sample)['status'])->toBe('done')
		->and(TholdSampleApi::get($this->c, $id)['lastread'])->toEqual(0);

	if ($dimensions) {
		$sample['dimensions']['listener_id'] = '1';
		expect(fn () => TholdSampleApi::submit($this->c, $sample))->toThrow(RuntimeException::class, 'NOT_FOUND');
	}
})->with([
	'syslog minute'    => ['syslog', 'critical_messages_per_minute', 'messages', []],
	'flowview traffic' => ['flowview', 'traffic_volume', 'bytes', [
		'exporter'  => '192.0.2.1', 'listener_id' => 1, 'if_index' => 3, 'direction' => 'ingress', 'engine_id' => 0,
		'filter_id' => 22, 'revision' => str_repeat('a', 64), 'filters' => str_repeat('c', 64)
	]]
]);

it('rejects oversized encoded metadata and never acknowledges a lost database write', function () {
	$grant               = &$GLOBALS['config']['thold_metric_bindings'][7];
	$grant['dimensions'] = array_fill_keys(range('a', 'p'), str_repeat(chr(1), 128));
	expect(fn () => TholdSampleApi::register($this->c, 7))->toThrow(InvalidArgumentException::class, 'INVALID_ARGUMENT');
	unset($grant['dimensions']);
	TholdSampleApi::register($this->c, 7);
	$this->db->exec('CREATE TRIGGER lost BEFORE INSERT ON plugin_thold_metric_sample BEGIN SELECT RAISE(IGNORE); END');
	$sample = $this->m + ['sample_id' => 'lost', 'value' => 1, 'timestamp' => time() - 2];
	expect(fn () => TholdSampleApi::submit($this->c, $sample))->toThrow(RuntimeException::class, 'UNAVAILABLE')
		->and($this->db->inTransaction())->toBeFalse();
});

it('never truncates a suppression decision after the dependency limit', function () {
	($this->create)();
	$this->db->exec('WITH RECURSIVE ids(n) AS (SELECT 2 UNION ALL SELECT n+1 FROM ids WHERE n<502)
		INSERT INTO thold_data(id,host_id,local_graph_id) SELECT n,42,5 FROM ids;
		INSERT INTO plugin_thold_api_dependencies SELECT 1,id FROM thold_data WHERE id<>1');
	expect(fn () => TholdDependencyApi::describe($this->c, 1))->toThrow(RuntimeException::class, 'UNAVAILABLE');
});

it('does not requeue a committed alert after a subscriber exception', function () {
	TholdSampleApi::register($this->c, 7);
	CactiStubs::willAlwaysReturn('api_plugin_hook_function', static fn () => throw new RuntimeException('subscriber failed'));
	TholdSampleApi::batch($this->c, [
		$this->m + ['sample_id' => 'first', 'value' => 93, 'timestamp' => time() - 2],
		$this->m + ['sample_id' => 'second', 'value' => 94, 'timestamp' => time() - 1]
	]);
	expect(TholdSampleApi::process($this->c, 7))->toHaveCount(1)
		->and(TholdSampleApi::process($this->c, 7))->toBe([])
		->and(TholdNotificationApi::counts($this->c)['pending'])->toBe(1);
});

it('does not strand later bindings behind twenty unprocessable ones', function () {
	$grants = &$GLOBALS['config']['thold_metric_bindings'];
	$base   = $grants[7];
	$grants = [];
	expect(TholdSampleApi::drain($this->c))->toBe([]);

	foreach (range(1, 21) as $id) {
		$grants[$id] = ['metric' => "record_$id"] + $base;
		TholdSampleApi::register($this->c, $id);
		TholdSampleApi::submit($this->c, [
			'binding_id' => $id, 'sample_id' => 'reading', 'provider' => 'syslog', 'timestamp' => time() - 60, 'value' => 3
		]);

		if ($id < 21) {
			$grants[$id]['definition']['trigger'] = -1;
		}
	}

	$results = TholdSampleApi::drain($this->c);
	expect($results)->toHaveCount(21)
		->and($results[1])->toBe(['error' => 'UNAVAILABLE'])
		->and($results[21])->toBe([])
		->and(TholdSampleApi::get($this->c, 21)['lastread'])->toEqual(3)
		->and($this->db->query("SELECT COUNT(*) FROM plugin_thold_metric_sample WHERE status='pending'")->fetchColumn())->toBe(20);
});

it('loads notification clocks before the rolling window for an ongoing episode', function () {
	$id      = ($this->create)();
	$now     = time();
	// SQLite datetime('now') is UTC, while the test adapter parses in PHP's time zone.
	$changed = gmdate('Y-m-d H:i:s', $now - 3600) . ' UTC';
	$this->db->exec("UPDATE thold_data SET thold_type=2,thold_alert=2,thold_fail_count=2,time_hi='90',time_fail_length=3,
		time_warning_fail_length=3,time_fail_trigger=1,time_warning_fail_trigger=2,repeat_alert=0,lastchanged='$changed';
		INSERT INTO plugin_thold_log (time,host_id,local_graph_id,threshold_id,status) VALUES
		($now-300,42,5,1,4),($now-120,42,5,1,1),($now-60,42,5,1,1)");
	$snapshot = TholdThresholdApi::get($this->c, $id);
	expect($snapshot['state']['alerted'])->toBeTrue()
		->and($snapshot['state']['last_alert'])->toBe($now - 300)
		->and(TholdEvaluationApi::evaluate($this->c, $snapshot, $snapshot, ['timestamp' => $now, 'value' => 93])['triggered'])->toBeFalse();
});

it('rejects registration after the service account is disabled in storage', function () {
	$this->db->exec("UPDATE user_auth SET enabled='' WHERE id=25");
	expect(fn () => TholdSampleApi::register($this->c, 7))->toThrow(RuntimeException::class, 'FORBIDDEN');
});

it('processes a configured local metric during the poller bottom hook', function () {
	require_once dirname(__DIR__, 2) . '/includes/polling.php';
	$before = $GLOBALS['config'];
	$sample = $this->m + ['sample_id' => 'from-poller', 'value' => 7, 'timestamp' => time() - 1];
	TholdSampleApi::register($this->c, 7);
	TholdSampleApi::submit($this->c, $sample);

	try {
		// Keep the RRD launcher isolated from the metrics worker under test.
		$GLOBALS['config']['base_path'] = __DIR__ . '/../Fixtures/no-rrd-launcher';
		$GLOBALS['config']['poller_id'] = 3;
		$this->db->exec('UPDATE host SET poller_id=3');
		thold_poller_bottom();
		expect(TholdSampleApi::submit($this->c, $sample)['status'])->toBe('done')
			->and(TholdSampleApi::get($this->c, 7)['lastread'])->toEqual(7);
	} finally {
		$GLOBALS['config'] = $before;
	}
});
