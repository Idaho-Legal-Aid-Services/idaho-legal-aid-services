/**
 * @file
 * assistant-widget.js: the one group of quick buttons under a reply.
 *
 * The server decides a reply's buttons and sends them as `buttons`
 * (QuickButtonPipeline). These tests check that the widget draws exactly
 * that list, once, and nothing from the older per-list fields; and they
 * keep the reproductions of what the older fields drew (the same button
 * twice, blank buttons, promised choices missing).
 *
 * The replies come from tests/fixtures/quick_buttons/: recorded_replies.json
 * is what the running site answered before the change, and
 * finalized_replies.json is the same replies with the pipeline's `buttons`
 * (QuickButtonLifecycleTest keeps that file in step with the PHP).
 */

import { test, describe } from 'node:test';
import assert from 'node:assert/strict';

import { buttonsIn, loadWidget, quickButtonReply, repeatedLabels, replyFor } from './_widget-harness.mjs';

const labels = (buttons) => buttons.map((button) => button.label);

describe('assistant-widget.js before the single button group (reproductions)', () => {
  test('an eviction-emergency reply draws "Apply for Help" twice', async () => {
    const reply = await replyFor(quickButtonReply('recorded_replies.json', 'eviction_notice'));
    const buttons = buttonsIn(reply);

    assert.equal(buttons.length, 7);
    assert.deepEqual(repeatedLabels(buttons), ['apply for help']);
    assert.equal(reply.querySelectorAll('.response-links').length, 1);
    assert.equal(reply.querySelectorAll('.escalation-actions').length, 1);
  });

  test('an eligibility reply draws two labels twice, once as a link and once as a chip', async () => {
    const reply = await replyFor(quickButtonReply('recorded_replies.json', 'eligibility'));

    assert.deepEqual(repeatedLabels(buttonsIn(reply)), ['legal advice line', 'our services']);
  });

  test('an out-of-scope reply draws three blank chips', async () => {
    const reply = await replyFor(quickButtonReply('recorded_replies.json', 'out_of_scope'));
    const blank = buttonsIn(reply).filter((button) => button.label === '');

    assert.equal(blank.length, 3);
  });

  test('the loop-break reply promises choices and draws none', async () => {
    const recorded = quickButtonReply('recorded_replies.json', 'loop_break');
    const reply = await replyFor(recorded);

    assert.match(recorded.message, /Choose one of these options/);
    assert.equal(recorded.topic_suggestions.length, 4);
    assert.deepEqual(buttonsIn(reply), []);
  });
});

describe('assistant-widget.js single button group', () => {
  test('draws the server list once, in order, and nothing from the older lists', async () => {
    const response = quickButtonReply('finalized_replies.json', 'eviction_notice');
    const reply = await replyFor(response);

    const groups = reply.querySelectorAll('.response-buttons');
    assert.equal(groups.length, 1);
    assert.equal(groups[0].getAttribute('role'), 'group');
    assert.equal(groups[0].getAttribute('aria-label'), 'Suggested next steps');

    assert.deepEqual(labels(buttonsIn(reply)), [
      'Legal Advice Line (Urgent)',
      'Apply for Help',
      'Call 911 (if in danger)',
      'Housing Resources',
    ]);
    assert.equal(reply.querySelectorAll('.response-links').length, 0, 'the links row is not drawn as well');
    assert.equal(reply.querySelectorAll('.escalation-actions').length, 0, 'the actions row is not drawn as well');
    // The older lists are still in the reply; the widget must ignore them.
    assert.equal(response.links.length, 4);
    assert.equal(response.actions.length, 3);
  });

  test('no recorded reply shows a label twice or a blank button once finalized', async () => {
    const ids = [
      'eviction_notice', 'deadline_today', 'talk_to_person', 'eligibility', 'loop_break',
      'unclear_message', 'apply', 'services_menu', 'out_of_scope', 'general_help', 'bare_topic',
    ];
    for (const id of ids) {
      const response = quickButtonReply('finalized_replies.json', id);
      const buttons = buttonsIn(await replyFor(response));

      assert.deepEqual(repeatedLabels(buttons), [], `${id}: no label twice`);
      assert.deepEqual(buttons.filter((button) => button.label.trim() === ''), [], `${id}: no blank button`);
      assert.deepEqual(labels(buttons), response.buttons.map((button) => button.label), `${id}: exactly the server list`);
    }
  });

  test('a link is an anchor with its destination and click tracking', async () => {
    const reply = await replyFor(quickButtonReply('finalized_replies.json', 'eligibility'));
    const links = Array.from(reply.querySelectorAll('.response-buttons a.response-link-btn')).map((a) => ({
      label: a.textContent,
      href: a.getAttribute('href'),
      track: a.getAttribute('data-assistant-track'),
    }));

    assert.deepEqual(links, [
      { label: 'Apply for Help', href: '/apply-for-help', track: 'apply_click' },
      { label: 'Legal Advice Line', href: '/Legal-Advice-Line', track: 'hotline_click' },
      { label: 'Our Services', href: '/services', track: 'services_click' },
    ]);
    assert.equal(reply.querySelectorAll('.response-buttons button').length, 0);
  });

  test('menu choices and follow-up chips are buttons; a menu keeps its own look', async () => {
    const reply = await replyFor(quickButtonReply('finalized_replies.json', 'loop_break'));
    const buttons = buttonsIn(reply);

    assert.deepEqual(labels(buttons), ['Find forms', 'Find guides', 'Apply for help', 'Call Legal Advice Line', 'Give Feedback']);
    assert.deepEqual(buttons.map((button) => button.tag), ['button', 'button', 'button', 'button', 'a']);
    assert.deepEqual(buttons.slice(0, 4).map((button) => button.cls), Array(4).fill('topic-suggestion-btn'));

    const followUp = buttonsIn(await replyFor(quickButtonReply('finalized_replies.json', 'apply')));
    assert.deepEqual(followUp.map((button) => [button.label, button.tag, button.cls]), [
      ['Check Eligibility', 'button', 'inline-suggestion-btn'],
    ]);
  });

  test('an empty list draws no buttons, even when older lists are present', async () => {
    const reply = await replyFor({
      type: 'escalation',
      message: 'Message only.',
      links: [{ label: 'Apply for Help', url: '/apply-for-help', type: 'apply' }],
      actions: [{ label: 'Call Hotline', url: '/Legal-Advice-Line', type: 'hotline' }],
      suggestions: [{ label: 'Find Forms', action: 'forms_finder' }],
      buttons: [],
    });

    assert.deepEqual(buttonsIn(reply), []);
    assert.equal(reply.querySelectorAll('.response-buttons').length, 0);
  });

  test('content blocks are still drawn beside the group', async () => {
    const reply = await replyFor(quickButtonReply('finalized_replies.json', 'apply'));

    assert.ok(reply.querySelectorAll('.cta-button').length >= 3, 'the three ways to apply keep their own buttons');
    assert.deepEqual(labels(buttonsIn(reply)), ['Check Eligibility']);
  });

  test('unusable entries are skipped and unsafe URLs are neutralised', async () => {
    const reply = await replyFor({
      type: 'refusal',
      message: 'm',
      buttons: [
        null,
        { id: 'x', label: '', kind: 'link', group: 'next', url: '/forms' },
        { id: 'bad', label: 'Bad', kind: 'link', group: 'next', url: 'javascript:alert(1)', type: 'link' },
        { id: 'forms', label: 'Find Forms', kind: 'link', group: 'next', url: '/forms', type: 'forms' },
      ],
    });

    assert.deepEqual(buttonsIn(reply).map((button) => [button.label, button.href]), [
      ['Bad', '#'],
      ['Find Forms', '/forms'],
    ]);
  });

  test('clicking a chip sends its label and selection as the next turn', async () => {
    const menu = quickButtonReply('finalized_replies.json', 'services_menu');
    const widget = await loadWidget([menu, quickButtonReply('finalized_replies.json', 'eligibility')]);
    const first = await widget.send('what services do you offer');

    const housing = Array.from(first.querySelectorAll('.response-buttons button')).find((b) => b.textContent === 'Housing');
    assert.ok(housing, 'the menu has a Housing choice');
    await widget.click(housing);

    assert.equal(widget.sent.length, 2);
    assert.equal(widget.sent[1].message, 'Housing');
    assert.equal(widget.sent[1].context.selection.button_id, housing.dataset.selectionButtonId);
    assert.equal(widget.sent[1].context.selection.label, 'Housing');
    assert.deepEqual(widget.errors, []);
  });

  test('a saved conversation restores the same single group', async () => {
    const response = quickButtonReply('finalized_replies.json', 'eviction_notice');
    const first = await loadWidget([response]);
    await first.send('I got an eviction notice');
    const saved = first.window.sessionStorage.getItem('ilas_assistant_state');
    assert.ok(saved, 'the conversation was saved');
    assert.ok(JSON.stringify(JSON.parse(saved)).includes('"buttons"'), 'the saved turn keeps its buttons');

    const second = await loadWidget([response], { savedState: saved });
    const toggle = second.document.querySelector('#assistant-toggle');
    if (toggle && !second.document.querySelector('.chat-message--assistant')) {
      toggle.dispatchEvent(new second.window.MouseEvent('click', { bubbles: true, cancelable: true }));
    }
    const restored = Array.from(second.document.querySelectorAll('.chat-message--assistant'))
      .find((message) => message.querySelector('.response-buttons'));

    assert.ok(restored, 'the restored reply has its button group');
    assert.deepEqual(labels(buttonsIn(restored)), response.buttons.map((button) => button.label));
    assert.deepEqual(repeatedLabels(buttonsIn(restored)), []);
  });
});

describe('assistant-widget.js fixed controls', () => {
  test('the panel offers each fixed action once', async () => {
    // Apply is the bar's button; the footer used to link the apply page as
    // well, so every reply with an Apply button showed Apply three times.
    const widget = await loadWidget([{ type: 'faq', message: 'm', buttons: [] }]);
    const panel = widget.document.querySelector('.assistant-panel');
    assert.ok(panel, 'the widget built its panel');

    const bar = Array.from(panel.querySelectorAll('.assistant-quick-actions .quick-action-btn'))
      .map((button) => button.dataset.action);
    assert.deepEqual(bar, ['forms', 'guides', 'faq', 'apply']);

    const footer = Array.from(panel.querySelectorAll('.assistant-panel-footer a')).map((link) => ({
      label: link.textContent.trim(),
      href: link.getAttribute('href'),
      track: link.getAttribute('data-assistant-track'),
    }));
    assert.deepEqual(footer, [{ label: 'Call Hotline', href: '/Legal-Advice-Line', track: 'hotline_click' }]);

    const applyLinks = Array.from(panel.querySelectorAll('a')).filter((link) => link.getAttribute('href') === '/apply-for-help');
    assert.equal(applyLinks.length, 0, 'nothing in the fixed panel links the apply page');
  });

  test('a reply does not repeat the bar\'s Forms, Guides and FAQs as chips', async () => {
    const response = quickButtonReply('finalized_replies.json', 'general_help');
    const reply = await replyFor(response);

    assert.deepEqual(response.suggestions.map((chip) => chip.label), ['Apply for Help', 'Find Forms', 'Find Guides', 'FAQs']);
    assert.deepEqual(labels(buttonsIn(reply)), ['Apply for Help']);
  });

  test('a bare topic word gets the four choices written for it', async () => {
    const before = await replyFor(quickButtonReply('recorded_replies.json', 'bare_topic'));
    assert.deepEqual(buttonsIn(before), [], 'they used to be built and not drawn');

    const after = buttonsIn(await replyFor(quickButtonReply('finalized_replies.json', 'bare_topic')));
    assert.deepEqual(labels(after), ['Find Custody forms', 'Read Custody guide', 'Apply for legal help', 'Call Legal Advice Line']);
    assert.deepEqual(after.map((button) => button.cls), Array(4).fill('topic-suggestion-btn'));
  });
});

describe('assistant-widget.js turns saved before the button list existed', () => {
  test('a reply without `buttons` is drawn from its older lists, as before', async () => {
    const reply = await replyFor({
      type: 'eligibility',
      message: 'ILAS provides free legal help.',
      links: [{ label: 'Apply for Help', url: '/apply-for-help', type: 'apply' }],
      suggestions: [{ label: 'Our Services', action: 'services_overview' }],
    });

    assert.equal(reply.querySelectorAll('.response-buttons').length, 0);
    assert.deepEqual(labels(buttonsIn(reply)), ['Apply for Help', 'Our Services']);
  });
});
