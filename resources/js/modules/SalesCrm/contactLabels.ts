export const channels: Record<string, string> = { phone: 'Telefon', email: 'E-mail', sms: 'SMS', office: 'W biurze', other: 'Inny kanał' }
export const directions: Record<string, string> = { inbound: 'Przychodzący', outbound: 'Wychodzący' }
export const outcomes: Record<string, string> = {
  reached: 'Nawiązano kontakt', no_answer: 'Brak odpowiedzi', message_left: 'Zostawiono wiadomość',
  declined: 'Odmowa', attempted: 'Próba bez potwierdzenia',
}
export const reasons: Record<string, string> = {
  time: 'Błędny czas', classification: 'Błędny kanał, kierunek lub wynik',
  follow_up: 'Błędny dalszy termin', multiple: 'Kilka błędnych pól',
}
