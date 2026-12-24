import { describe, expect, it } from 'vitest'
import { addAmounts, percentOfAmount, subtractAmounts, timesAmount } from '@/lib/money'
import { fixture } from '@/test/php'

/** The contract Money (app/Support/Money.php) is held to as well: tests/Fixtures/amounts.json. */
const contract = fixture('amounts') as Record<'add' | 'subtract', [string, string, string][]> & Record<'times' | 'percent', [string, number, string][]>

/** An amount at the two decimals the server writes, whatever it has. */
const atTwo = (amount: string) => addAmounts(amount, '0.00')

describe('arithmetic on amounts', () => {
  it('comes to what the server’s does', () => {
    for (const [a, b, comes] of contract.add) expect(atTwo(addAmounts(a, b)), `${a} + ${b}`).toBe(comes)
    for (const [a, b, comes] of contract.subtract) expect(atTwo(subtractAmounts(a, b)), `${a} - ${b}`).toBe(comes)
    for (const [amount, times, comes] of contract.times) expect(atTwo(timesAmount(amount, times)), `${amount} × ${times}`).toBe(comes)
    for (const [amount, percent, comes] of contract.percent) expect(atTwo(percentOfAmount(amount, percent)), `${percent}% of ${amount}`).toBe(comes)
  })
})

describe('one amount less another', () => {
  it('is exact where a float is not', () => {
    expect(subtractAmounts('0.30', '0.10')).toBe('0.20')
    // As floats: 0.20000000000000018 and 9007199254740992.
    expect(subtractAmounts('1.10', '0.90')).toBe('0.20')
    expect(subtractAmounts('9007199254740993.00', '0.00')).toBe('9007199254740993.00')
  })

  it('has the decimals of whichever has more', () => {
    expect(subtractAmounts('120000.00', '24000')).toBe('96000.00')
    expect(subtractAmounts('120000', '24000.50')).toBe('95999.50')
    expect(subtractAmounts('120000', '24000')).toBe('96000')
  })

  it('goes below zero, and takes amounts that are', () => {
    expect(subtractAmounts('30', '50.00')).toBe('-20.00')
    expect(subtractAmounts('0.00', '0.05')).toBe('-0.05')
    expect(subtractAmounts('100.00', '-20.50')).toBe('120.50')
    expect(subtractAmounts('-20.50', '-20.50')).toBe('0.00')
  })

  it('refuses what is not an amount', () => {
    for (const text of ['', ' 5', '1,000', '۵', '1e3', '5.', '5\n', '--5']) {
      expect(() => subtractAmounts(text, '0')).toThrow(RangeError)
      expect(() => subtractAmounts('0', text)).toThrow(RangeError)
    }
  })
})

describe('two amounts added', () => {
  it('are exact where floats are not, with the decimals of whichever has more', () => {
    // As floats: 0.30000000000000004 and 9007199254740992.
    expect(addAmounts('0.10', '0.20')).toBe('0.30')
    expect(addAmounts('9007199254740992', '1')).toBe('9007199254740993')
    expect(addAmounts('96000', '24000.50')).toBe('120000.50')
    expect(addAmounts('999999999999.99', '0.01')).toBe('1000000000000.00')
  })

  it('take amounts below zero, and nothing left is not below it', () => {
    expect(addAmounts('-20.50', '20')).toBe('-0.50')
    expect(addAmounts('-20.50', '20.5')).toBe('0.00')
    expect(addAmounts('-0', '-0.00')).toBe('0.00')
  })
})

describe('an amount several times over', () => {
  it('is exact at its own decimals', () => {
    // As floats: 0.20999999999999996 and 3.3000000000000003.
    expect(timesAmount('0.03', 7)).toBe('0.21')
    expect(timesAmount('1.10', 3)).toBe('3.30')
    expect(timesAmount('30000.00', 10_000)).toBe('300000000.00')
    expect(timesAmount('9007199254740993', 1)).toBe('9007199254740993')
    expect([timesAmount('-12.50', 2), timesAmount('-12.50', 0), timesAmount('5', 0)]).toEqual(['-25.00', '0.00', '0'])
  })

  it('takes a whole number of times alone', () => {
    expect(() => timesAmount('5', 1.5)).toThrow(RangeError)
    expect(() => timesAmount('', 1)).toThrow(RangeError)
  })
})

describe('a percent of an amount', () => {
  it('is whole Toman rounded down, as Money::percentOf() takes it', () => {
    expect(percentOfAmount('120000.00', 20)).toBe('24000')
    expect(percentOfAmount('999.00', 10)).toBe('99')
    expect(percentOfAmount('9.99', 10)).toBe('0')
    expect(percentOfAmount('999999999999.99', 100)).toBe('999999999999')
    expect(percentOfAmount('120000', 0)).toBe('0')
    // Towards zero, as bcmath cuts.
    expect(percentOfAmount('-999.00', 10)).toBe('-99')
  })

  it('takes a whole percent of an amount alone', () => {
    expect(() => percentOfAmount('5', 12.5)).toThrow(RangeError)
    expect(() => percentOfAmount('', 10)).toThrow(RangeError)
  })
})
