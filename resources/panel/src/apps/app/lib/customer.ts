import type { StoreCustomer } from '@/lib/api-types'

/** A customer's first and last name as one, whichever of them they have; null for one who shows neither. */
export function customerName(customer: Pick<StoreCustomer, 'first_name' | 'last_name'>): string | null {
  return [customer.first_name, customer.last_name].filter(Boolean).join(' ') || null
}
