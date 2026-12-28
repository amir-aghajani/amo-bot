import { describe, expect, it } from 'vitest'
import { NO_QUOTA_BUILT, NO_QUOTA_MOVE, NO_QUOTA_PLAN, NO_QUOTA_TEST, NO_QUOTA_TRAFFIC, noQuota } from '@/lib/quota'
import { phpText } from '@/test/php'

describe('a server whose panel holds no traffic limit', () => {
  it('says so itself; any other says nothing of it', () => {
    expect(noQuota({ no_quota: true })).toBe(true)
    expect(noQuota({})).toBe(false)
  })

  it('is refused a limit in the server’s own words', () => {
    expect(NO_QUOTA_PLAN).toBe(phpText('Modules/Catalog/Services/ServerSelector', 'NO_QUOTA'))
    expect(NO_QUOTA_MOVE).toBe(phpText('Modules/Catalog/Services/ServerSelector', 'NO_QUOTA_MOVE'))
    expect(NO_QUOTA_BUILT).toBe(phpText('Modules/Catalog/Services/CustomServices', 'NO_QUOTA'))
    expect(NO_QUOTA_TRAFFIC).toBe(phpText('Modules/Subscriptions/Services/SubscriptionActions', 'NO_QUOTA_TRAFFIC'))
    expect(NO_QUOTA_TEST).toBe(phpText('Modules/Subscriptions/Services/TestServers', 'NO_QUOTA'))
  })
})
