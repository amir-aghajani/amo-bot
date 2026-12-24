/**
 * Whether a request's field only says what its sender was shown as they pressed (`expected_amount`, `expected_gifts`…):
 * the server checks it, it asks for nothing. It moves by itself — a rate, a gift used up by the very request whose answer
 * was lost —, so it never makes another change of the same one: no `Idempotency-Key` is told by it, in the panels
 * (lib/use-request-key) nor in the mini app (apps/app/lib/attempt).
 */
export function isShownField(name: string): boolean {
  return name.startsWith('expected_')
}
