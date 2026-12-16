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
	$this->db                                 = $db = $GLOBALS['local_db_cnn_id'] = new PDO('sqlite::memory:');
	CactiStubs::$configOptions['auth_method'] = 1;
	CactiStubs::$allowedGraphs                = [5];
	CactiStubs::willAlwaysReturn('db_fetch_cell_prepared',1);
	CactiStubs::willAlwaysReturn('is_realm_allowed',true);
	$this->c   = ['source'=>'cli', 'user_id'=>25];
	$this->m   = ['device_id'=>42, 'provider'=>'syslog', 'metric'=>'critical', 'interval'=>60, 'units'=>'messages'];
	$this->def = ['thold_hi'=>90, 'trigger'=>2, 'warning_trigger'=>2, 'repeat_alert'=>3];
	$schema    = file_get_contents(dirname(__DIR__,2) . '/includes/api/storage.sql');
	$db->exec(str_replace(' ENGINE=InnoDB','',preg_replace('/,\s*INDEX thold_metric_expiry[^\n]+|,\s*INDEX thold_metric_ready[^,\n]+\(binding,status,event_time\)/','',$schema)));
	$db->exec("CREATE TABLE host(id INT,poller_id INT);
		INSERT INTO host VALUES(42,1);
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
			prev_thold_alert INT,notify_alert INT DEFAULT 8,notify_warning INT);
		CREATE TABLE thold_template (id INT, data_template_id INT,data_source_name TEXT,thold_type INT,thold_hi TEXT,thold_low TEXT,
			thold_warning_hi TEXT,thold_warning_low TEXT,thold_fail_trigger INT,thold_warning_fail_trigger INT,repeat_alert INT);
		INSERT INTO thold_template VALUES (4,17,'traffic_in',0,'120','5','100','10',3,3,4);
		CREATE TABLE plugin_thold_log (id INTEGER PRIMARY KEY,time INT,host_id INT,local_graph_id INT,threshold_id INT,
			threshold_value TEXT,current TEXT,status INT,type INT,description TEXT);
		CREATE TABLE plugin_notification_lists(id INT,enabled TEXT,emails TEXT,bcc_emails TEXT);
		INSERT INTO plugin_notification_lists VALUES (8,'on','test@example.org','');
		CREATE TABLE notification_queue (id INTEGER PRIMARY KEY,host_id INT DEFAULT 42,object_id INT DEFAULT 1,
			object_name TEXT,topic TEXT DEFAULT 'thold_mail',notification_list_id INT,event_data TEXT,
			process_id INT DEFAULT 0,attempt_count INT DEFAULT 0,next_attempt TEXT,event_processed INT DEFAULT 0,error_code INT DEFAULT 0)");
	$this->create = fn () =>TholdThresholdApi::create($this->c,5,90,'traffic',['thold_hi'=>'90', 'thold_low'=>'2']);
});

afterEach(function () {
	$GLOBALS['local_db_cnn_id']     = $this->old;
	$GLOBALS['config']['poller_id'] = $this->poller;
});

it('checks the graph and poller for threshold lookup and updates',function () {
	$c  = $this->c;
	$id = ($this->create)();
	TholdThresholdApi::update($c,$id,['thold_hi'=>95]);
	expect(TholdThresholdApi::find($c,'device',42,0,1)[0]['id'])->toBe($id)
		->and(TholdThresholdApi::find($c,'data_source',51))->toHaveCount(1)
		->and(TholdThresholdApi::find($c + ['poller_id'=>2],'graph',5))->toBe([])
		->and(TholdThresholdApi::setEnabled($c,$id,false))->toBeTrue()
		->and(TholdThresholdApi::setEnabled($c,$id,true))->toBeTrue()
		->and(TholdStateApi::get($c,$id)['active'])->toBeFalse()
		->and(fn () =>TholdThresholdApi::find($c,'unsupported',5))->toThrow(InvalidArgumentException::class)
		->and(fn () =>TholdThresholdApi::create($c,7,90,'x',['thold_hi'=>1]))->toThrow(RuntimeException::class,'NOT_FOUND')
		->and(fn () =>TholdThresholdApi::create($c,5,11,'x',['thold_hi'=>1]))->toThrow(RuntimeException::class,'NOT_FOUND')
		->and(fn () =>TholdStateApi::get($c + ['poller_id'=>2],$id))->toThrow(RuntimeException::class,'NOT_FOUND');

	foreach ([['bad'=>1], ['thold_hi'=>'U'], ['repeat_alert'=>-1], ['thold_hi'=>1, 'thold_low'=>2]] as $bad) {
		expect(fn () =>TholdThresholdApi::validate($bad))->toThrow(InvalidArgumentException::class);
	}
	CactiStubs::$allowedGraphs = [];
	expect(fn () =>TholdStateApi::get($c,$id))->toThrow(RuntimeException::class,'NOT_FOUND');
	CactiStubs::$configOptions['auth_method'] = 0;
	expect(fn () =>TholdStateApi::get($c,$id))->toThrow(RuntimeException::class,'FORBIDDEN');
});

it('synchronizes linked limits only and preserves the local override',function () {
	$c = $this->c;
	$a = ($this->create)();
	$b = ($this->create)();
	$this->db->exec("UPDATE thold_data SET thold_template_id=4; UPDATE thold_data SET template_enabled='on' WHERE id=1");
	expect(fn () =>TholdThresholdApi::update($c,$a,['thold_hi'=>2]))->toThrow(RuntimeException::class,'LOCKED_DEFINITION')
		->and(fn () =>TholdTemplateApi::preview($c,$a,3))->toThrow(RuntimeException::class,'NOT_FOUND')
		->and(TholdTemplateApi::apply($c,4,[$a, $b]))->toBe([1=>'updated', 2=>'overridden'])
		->and(TholdTemplateApi::apply($c,4,[$a]))->toBe([1=>'current'])
		->and($this->db->query('SELECT thold_hi FROM thold_data ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))->toBe(['120', '90']);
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
	$this->db->exec('UPDATE plugin_thold_api_samples SET received=1');
	TholdSampleApi::submit($c,$sample(5,40));
	expect(TholdSampleApi::prune($c,$key))->toBe(5)
		->and($this->db->query('SELECT status FROM plugin_thold_api_samples')->fetchColumn())->toBe('pending');
});

it('rolls back an unrouteable delivery and validates metric ownership and payloads',function () {
	$c        = $this->c;
	$m        = $this->m;
	$register = fn ($extra,$list = 8) =>TholdSampleApi::register($c,$extra + $m,$this->def,$list);

	foreach ([['provider'=>'bad name'], ['dimensions'=>[1]], ['device_id'=>-1], ['units'=>''], ['interval'=>0]] as $bad) {
		expect(fn () =>$register($bad))->toThrow(InvalidArgumentException::class);
	}
	CactiStubs::$allowedGraphs = [5, 6];
	expect(fn () =>$register(['graph_id'=>7]))->toThrow(RuntimeException::class,'NOT_FOUND')
		->and(fn () =>$register(['graph_id'=>6]))->toThrow(RuntimeException::class,'NOT_FOUND')
		->and(fn () =>TholdSampleApi::batch($c,[]))->toThrow(InvalidArgumentException::class);
	expect(fn () =>$register(['graph_id'=>5],99))->toThrow(RuntimeException::class,'NOT_FOUND');
	$key    = $register(['graph_id'=>5]);
	$this->db->exec("UPDATE plugin_notification_lists SET enabled='' WHERE id=8");
	$record = $m + ['timestamp'=>time() - 2, 'sample_id'=>'s1', 'value'=>95];
	expect(fn () =>TholdSampleApi::batch($c,[$record, $m]))->toThrow(InvalidArgumentException::class)
		->and($this->db->query('SELECT COUNT(*) FROM plugin_thold_api_samples')->fetchColumn())->toBe(0);
	TholdSampleApi::batch($c,[$record, ['timestamp'=>time() - 1, 'sample_id'=>'s2'] + $record]);
	expect(fn () =>TholdSampleApi::process($c,$key))->toThrow(RuntimeException::class,'UNAVAILABLE')
		->and(fn () =>TholdSampleApi::process($c,$key,0))->toThrow(InvalidArgumentException::class)
		->and($this->db->query("SELECT COUNT(*) FROM plugin_thold_api_samples WHERE status='pending'")->fetchColumn())->toBe(2);
});

it('drains the other bindings when the oldest one cannot be delivered',function () {
	$c = $this->c;
	$m = $this->m;
	$this->db->exec("INSERT INTO plugin_notification_lists VALUES (9,'on','',''),(10,'on','','bcc@example.org')");
	$keys = [];

	foreach ([9, 10] as $list) {
		$metric        = ['metric'=>"list_$list"] + $m;
		$keys[$list]   = TholdSampleApi::register($c,$metric,$this->def,$list);
		$record        = $metric + ['value'=>95];
		TholdSampleApi::batch($c,[$record + ['timestamp'=>time() - 2, 'sample_id'=>'s1'], $record + ['timestamp'=>time() - 1, 'sample_id'=>'s2']]);
		$this->db->exec('UPDATE plugin_thold_api_samples SET received=received-10');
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
	expect(fn () =>thold_api_statement('SELECT * FROM missing'))->toThrow(RuntimeException::class,'UNAVAILABLE');
	$this->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_SILENT);
	expect(fn () =>thold_api_statement('SELECT * FROM missing'))->toThrow(RuntimeException::class,'UNAVAILABLE');
	$GLOBALS['local_db_cnn_id'] = null;
	expect(fn () =>thold_api_db())->toThrow(RuntimeException::class,'UNAVAILABLE');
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
	$key     = TholdSampleApi::register($c,$this->m,$this->def);
	$reading = ['value'=>99, 'timestamp'=>time()];
	TholdSampleApi::submit($c,$this->m + $reading + ['sample_id'=>'worker1']);
	expect(TholdSampleApi::drain($c))->toBe([$key=>[]])->and(TholdSampleApi::drain($c))->toBe([])
		->and(TholdEvaluationApi::evaluate($c,['definition'=>$this->def],['state'=>['thold_alert'=>0, 'thold_fail_count'=>0, 'thold_warning_fail_count'=>0]],$reading)['level'])->toBe('alert');
});
