/**
 * Hookshot_Bombbag_Plan::decide(): what the bombbag_subscribe bridge does with one
 * incoming payload (create, add to list, already on list, or skip), with no database.
 */

import { describe, it, assert } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { runPhpJson } from '../../xophz-compass/tests/harness/php-executor.mjs';

const PLAN = '/var/www/html/wp-content/plugins/xophz-compass-hookshot/includes/class-hookshot-bombbag-plan.php';

/** A JS value as a PHP expression (nowdoc JSON, decoded to arrays). */
function lit(value) {
  return `json_decode(<<<'JSON'\n${JSON.stringify(value)}\nJSON\n, true)`;
}

function decide(payload, config, existing = null, onList = false) {
  return runPhpJson(`
    require_once '${PLAN}';
    echo json_encode( Hookshot_Bombbag_Plan::decide( ${lit(payload)}, ${lit(config)}, ${lit(existing)}, ${onList ? 'true' : 'false'} ) );
  `);
}

const PLANNER = {
  name_field: 'name',
  consent_field: 'marketingConsent',
  skip_values: ['opt_out'],
  source: 'planner_purchase',
  tag_fields: ['tier'],
  list_id: 7,
};

describe('Hookshot bombbag plan: new subscribers', () => {
  it('creates a planner buyer with split name, source, list and tier tag', () => {
    const res = decide({ email: ' Jane@Example.com ', name: 'Jane Q Doe', tier: 'apprentice', marketingConsent: null }, PLANNER);
    assert.strictEqual(res.action, 'create');
    assert.deepStrictEqual(res.subscriber, { email: 'jane@example.com', first_name: 'Jane', last_name: 'Q Doe', source: 'planner_purchase' });
    assert.strictEqual(res.list_id, 7);
    assert.deepStrictEqual(res.tags, ['tier:apprentice']);
  });

  it('keeps a single-word name as the first name', () => {
    const res = decide({ email: 'cher@example.com', name: 'Cher', tier: 'magus' }, PLANNER);
    assert.strictEqual(res.subscriber.first_name, 'Cher');
    assert.strictEqual(res.subscriber.last_name, '');
  });

  it('adds no tag when the tier is empty or missing', () => {
    assert.deepStrictEqual(decide({ email: 'a@example.com', tier: '' }, PLANNER).tags, []);
    assert.deepStrictEqual(decide({ email: 'b@example.com' }, PLANNER).tags, []);
  });

  it('keeps legacy behavior when no new options are set', () => {
    const res = decide({ email: 'lee@example.com', first_name: 'Lee', last_name: 'Park', name: 'Ignored Name' }, { list_id: 7 });
    assert.strictEqual(res.action, 'create');
    assert.deepStrictEqual(res.subscriber, { email: 'lee@example.com', first_name: 'Lee', last_name: 'Park' });
    assert.deepStrictEqual(res.tags, []);
  });
});

describe('Hookshot bombbag plan: skips', () => {
  it('skips a buyer who said no to marketing', () => {
    const res = decide({ email: 'no@example.com', marketingConsent: 'opt_out' }, PLANNER);
    assert.deepStrictEqual(res, { action: 'skip', reason: 'opt_out' });
  });

  it('skips a payload with no email', () => {
    assert.deepStrictEqual(decide({ name: 'Nobody' }, PLANNER), { action: 'skip', reason: 'no_email' });
    assert.deepStrictEqual(decide({ email: '   ' }, PLANNER), { action: 'skip', reason: 'no_email' });
  });
});

describe('Hookshot bombbag plan: existing subscribers', () => {
  it('adds an existing active subscriber to the list', () => {
    const res = decide({ email: 'old@example.com', tier: 'scholar' }, PLANNER, { id: 5, status: 'active' }, false);
    assert.deepStrictEqual(res, { action: 'add_to_list', subscriber_id: 5, list_id: 7, tags: ['tier:scholar'] });
  });

  it('adds an unsubscribed subscriber to the list without touching their status', () => {
    const res = decide({ email: 'gone@example.com' }, PLANNER, { id: 6, status: 'unsubscribed' }, false);
    assert.strictEqual(res.action, 'add_to_list');
    assert.strictEqual(res.subscriber_id, 6);
    assert.strictEqual('status' in res, false);
    assert.strictEqual('subscriber' in res, false);
  });

  it('reports a subscriber already on the list', () => {
    const res = decide({ email: 'here@example.com', tier: 'magus' }, PLANNER, { id: 8, status: 'active' }, true);
    assert.deepStrictEqual(res, { action: 'already_on_list', subscriber_id: 8, tags: ['tier:magus'] });
  });

  it('reports already_on_list when there is no list configured', () => {
    const res = decide({ email: 'x@example.com' }, { source: 'planner_purchase' }, { id: 9, status: 'active' }, false);
    assert.strictEqual(res.action, 'already_on_list');
  });
});
