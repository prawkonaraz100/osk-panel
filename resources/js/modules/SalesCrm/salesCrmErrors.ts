import { ApiError } from '../ResourcesCore/api'

export type SalesCrmReadFailure = {
  message: string
  retryable: boolean
}

export function salesCrmReadFailure(caught: unknown, resource: string): SalesCrmReadFailure {
  if (caught instanceof ApiError) {
    if (caught.status === 401) {
      return { message: 'Sesja wygasła. Zaloguj się ponownie, aby kontynuować.', retryable: false }
    }
    if (caught.status === 403) {
      return { message: 'Nie masz uprawnień do odczytu: ' + resource + '.', retryable: false }
    }
    if (caught.status === 404) {
      return { message: resource + ' nie jest już dostępny.', retryable: false }
    }
  }

  return { message: 'Nie udało się pobrać: ' + resource + '. Sprawdź połączenie i spróbuj ponownie.', retryable: true }
}
