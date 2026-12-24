import { expect, it } from 'vitest'
import { customerName } from '@/apps/app/lib/customer'

it('names a customer by whichever of their names they have', () => {
  expect(customerName({ first_name: 'سارا', last_name: 'احمدی' })).toBe('سارا احمدی')
  expect(customerName({ first_name: 'سارا', last_name: null })).toBe('سارا')
  expect(customerName({ first_name: null, last_name: 'احمدی' })).toBe('احمدی')
  expect(customerName({ first_name: '', last_name: null })).toBeNull()
})
