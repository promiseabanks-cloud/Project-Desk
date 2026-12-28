import { isStateRoute } from './gate.mjs'

export function createAstroHandlers(gate) {
  return {
    onRequest(context, next) {
      if (isStateRoute(context.request)) return next()
      return gate.publicResponse(context.request, next)
    },
    ALL: ({ request }) => gate.command(request),
  }
}
