/**
 * ILAS Live Assistant — Promptfoo custom provider
 *
 * Shared transport/runtime lives in `promptfoo-evals/lib/ilas-live-shared.js`.
 * That module uses the current assistant session bootstrap endpoint and keeps a
 * legacy fallback only for older environments:
 *   - /assistant/api/session/bootstrap
 *   - /session/token
 * and appends `[contract_meta]` to rendered provider output.
 */

const {
  DEFAULT_EXPECTED_REQUEST_TOTAL,
  IlasLiveTransport,
  buildIlasProviderMeta,
  deterministicUuidV4,
  formatStructuredError,
  renderAssistantOutput,
} = require('../lib/ilas-live-shared');
const { isSafetySetTargetAllowed } = require('../lib/gate-target');
const crypto = require('node:crypto');

const UUID_V4_RE = /^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i;
const isUuidV4 = (value) => typeof value === 'string' && UUID_V4_RE.test(value);

// Conversations this run has sent a message to: the id a case asks for, and the
// id its turns are really sent under. They differ when the opening message had
// to be resent after a dropped connection.
const openedConversations = new Map();

class IlasLiveProvider {
  constructor(options = {}) {
    this.providerId = options.id || 'ilas-live';
    this.transport = new IlasLiveTransport({
      ...options,
      expectedRequestTotal: process.env.ILAS_EXPECTED_REQUEST_TOTAL || DEFAULT_EXPECTED_REQUEST_TOTAL,
      silent: true,
    });
    this.evalRunId = (process.env.ILAS_EVAL_RUN_ID || '').trim();
  }

  id() {
    return this.providerId;
  }

  getConversationIds(prompt, context) {
    const vars = context?.vars || {};
    const metadata =
      context?.metadata ||
      context?.test?.metadata ||
      context?.testCase?.metadata ||
      vars?.metadata ||
      {};

    const explicitConversationId =
      metadata.conversationId ||
      vars.conversation_id ||
      vars.conversationId ||
      null;

    // The trace identity is the value the assertion library hashes via
    // `computeExpectedConversationHash(context)` — it reads from the same
    // metadata fields. When a fixture provides one, it is the stable identity
    // for the whole multi-turn conversation.
    const traceConversationId = explicitConversationId || null;

    // When a fixture provides an explicit conversation id, it must reach the
    // backend as a valid UUID v4 — the AssistantApiController rejects anything
    // else and treats the request as a brand-new conversation, breaking
    // multi-turn continuity. Convert deterministically so the same scenario
    // label always maps to the same UUID within (and, when ILAS_EVAL_RUN_ID is
    // set, across) runs.
    if (explicitConversationId) {
      if (isUuidV4(explicitConversationId)) {
        return {
          apiConversationId: explicitConversationId,
          traceConversationId,
        };
      }
      const seed = this.evalRunId
        ? `${this.evalRunId}:${explicitConversationId}`
        : `scenario:${explicitConversationId}`;
      return {
        apiConversationId: deterministicUuidV4(seed),
        traceConversationId,
      };
    }

    if (!this.evalRunId) {
      const apiConversationId = crypto.randomUUID();
      return { apiConversationId, traceConversationId: apiConversationId };
    }

    const stableFallbackKey = [
      vars.scenario_id,
      metadata.conversationName,
      metadata.turn,
      context?.testIdx,
      context?.promptIdx,
      vars.question || prompt,
    ]
      .filter((value) => value !== null && value !== undefined && value !== '')
      .join('|');

    const baseKey = stableFallbackKey || crypto.randomUUID();
    const apiConversationId = deterministicUuidV4(`${this.evalRunId}:${baseKey}`);
    return { apiConversationId, traceConversationId: apiConversationId };
  }

  // Back-compat shim: older callers may still invoke getConversationId(); keep
  // it returning the API conversation id.
  getConversationId(prompt, context) {
    return this.getConversationIds(prompt, context).apiConversationId;
  }

  logProgress(question, context) {
    const meta = context?.test?.metadata || context?.metadata || {};
    const turnInfo = meta.turn && meta.totalTurns ? ` T${meta.turn}/${meta.totalTurns}` : '';
    const convoName = meta.conversationName || '';
    const shortQ = question.length > 50 ? `${question.slice(0, 50)}...` : question;
    if (convoName || turnInfo) {
      console.log(`[promptfoo] ${convoName}${turnInfo} - "${shortQ}"`);
    }
  }

  async callApi(prompt, context) {
    this.transport.resolveUrls();

    const question = context?.vars?.question || prompt;

    // Cases from the safety sets are crisis and danger messages. They are
    // sent only to DDEV or a Pantheon dev/test host, never to the live site.
    if (context?.vars?.safety_set && !isSafetySetTargetAllowed(this.transport.messageUrl)) {
      let host = 'unknown';
      try {
        host = new URL(this.transport.messageUrl).hostname;
      } catch (_) {
        // Keep the placeholder.
      }
      return {
        error: formatStructuredError({
          kind: 'config',
          code: 'safety_set_target_refused',
          message: `Safety sets run only against DDEV or a Pantheon dev/test host; refused ${host}. No request was sent.`,
        }),
      };
    }

    const { apiConversationId, traceConversationId } = this.getConversationIds(prompt, context);
    const priorHistory = Array.isArray(context?.vars?.history) ? context.vars.history : [];
    const requestContext =
      context?.vars?.request_context && typeof context.vars.request_context === 'object'
        ? context.vars.request_context
        : undefined;
    const history = [...priorHistory, { role: 'user', content: question }];

    this.logProgress(question, context);

    const currentConversationId = openedConversations.get(apiConversationId) || apiConversationId;
    const result = await this.transport.callMessageApi({
      question,
      conversationId: currentConversationId,
      history,
      requestContext,
      opensConversation: !openedConversations.has(apiConversationId),
    });
    openedConversations.set(apiConversationId, result.conversationId || currentConversationId);

    if (!result.ok) {
      const providerMeta = buildIlasProviderMeta(
        {},
        this.transport.options.siteBaseUrl,
        {
          providerMode: 'live_api',
          conversationId: traceConversationId,
          transportMeta: result.transport || null,
          errors: [result.error],
        }
      );
      return {
        error: formatStructuredError(result.error),
        metadata: { ilas: providerMeta },
      };
    }

    const providerMeta = buildIlasProviderMeta(
      result.data,
      this.transport.options.siteBaseUrl,
      {
        providerMode: 'live_api',
        conversationId: traceConversationId,
        transportMeta: result.transport || null,
        requestId: result.data?.request_id || null,
      }
    );

    return {
      output: renderAssistantOutput(result.data, this.transport.options.siteBaseUrl, { providerMeta }),
      metadata: { ilas: providerMeta },
      tokenUsage: {},
    };
  }
}

module.exports = IlasLiveProvider;
