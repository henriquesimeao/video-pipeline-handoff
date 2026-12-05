/**
 * Error answered to the client as `{"error": {"code", "message"}}` with an HTTP status. Optional extras set
 * with `Object.assign`: `tail` (output lines, answered as `log_tail`) and `headers` (set on the answer, e.g.
 * `retry-after`).
 * Messages never contain the token, and paths only as the client sent them (relative to MEDIA_ROOT).
 */
export class HttpError extends Error {
  /**
   * @param {number} status
   * @param {string} code stable, snake_case
   * @param {string} message
   */
  constructor(status, code, message) {
    super(message);
    this.name = 'HttpError';
    this.status = status;
    this.code = code;
  }
}

/** 422 for a request whose shape or values are wrong. */
export function invalid(code, message) {
  return new HttpError(422, code, message);
}
