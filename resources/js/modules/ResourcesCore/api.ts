import { ref } from 'vue'

export const officeContextChanged = ref(false)

export type ApiErrorPayload = {
  code?: string
  message?: string
  results?: Array<{
    training_session_id: string
    current_version: number
    expected_version: number
    eligible: boolean
    reason: string
    message?: string
  }>
  error?: {
    code?: string
    message?: string
    fields?: Record<string, string[]>
    request_id?: string
  }
}

export class ApiError extends Error {
  constructor(
    public readonly status: number,
    public readonly code: string,
    message: string,
    public readonly fields: Record<string, string[]> = {},
    public readonly payload: ApiErrorPayload = {},
  ) {
    super(message)
  }
}

function csrfToken(): string {
  return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? ''
}

function uuid(): string {
  if (globalThis.crypto?.randomUUID) {
    return globalThis.crypto.randomUUID()
  }

  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (character) => {
    const random = Math.floor(Math.random() * 16)
    const value = character === 'x' ? random : (random & 0x3) | 0x8
    return value.toString(16)
  })
}

function unauthenticatedLoginUrl(): string | null {
  if (['/login', '/register', '/forgot-password', '/reset-password'].includes(window.location.pathname)) {
    return null
  }

  const returnUrl = window.location.pathname + window.location.search

  return '/login?return_url=' + encodeURIComponent(returnUrl)
}

export function officeHeaders(): Record<string, string> {
  const context = document.querySelector<HTMLMetaElement>('meta[name="office-context"]')?.content
  return context ? { 'X-Office-Context': context } : {}
}

export async function api<T>(
  path: string,
  init: RequestInit & { idempotent?: boolean; redirectOnUnauthorized?: boolean } = {},
): Promise<{ data: T; etag: string | null }> {
  const { idempotent, redirectOnUnauthorized = true, ...requestInit } = init
  const headers = new Headers(requestInit.headers)
  headers.set('Accept', 'application/json')
  headers.set('X-Request-Id', uuid())
  if (path.startsWith('/api/v1/') && !path.startsWith('/api/v1/auth/')) {
    for (const [name, value] of Object.entries(officeHeaders())) headers.set(name, value)
  }

  if (requestInit.body !== undefined) {
    headers.set('Content-Type', 'application/json')
  }

  const token = csrfToken()
  if (token) {
    headers.set('X-CSRF-TOKEN', token)
  }

  if (idempotent) {
    headers.set('Idempotency-Key', uuid())
  }

  const response = await fetch(path, {
    ...requestInit,
    credentials: 'same-origin',
    headers,
  })
  const rawBody = await response.text()

  if (!response.ok) {
    if (response.status === 401 && redirectOnUnauthorized) {
      const loginUrl = unauthenticatedLoginUrl()
      if (loginUrl !== null) {
        window.location.assign(loginUrl)
      }
    }

    let payload: ApiErrorPayload = {}
    if (rawBody.trim() !== '') {
      try {
        payload = JSON.parse(rawBody) as ApiErrorPayload
      } catch {
        // Keep the safe generic fallback.
      }
    }

    if (payload.error?.code === 'OFFICE_CONTEXT_CHANGED') officeContextChanged.value = true
    throw new ApiError(
      response.status,
      payload.error?.code ?? payload.code ?? 'REQUEST_FAILED',
      payload.error?.message ?? payload.message ?? 'Nie udało się wykonać operacji.',
      payload.error?.fields ?? {},
      payload,
    )
  }

  if (rawBody.trim() === '') {
    return { data: undefined as T, etag: response.headers.get('ETag') }
  }

  return {
    data: JSON.parse(rawBody) as T,
    etag: response.headers.get('ETag'),
  }
}
