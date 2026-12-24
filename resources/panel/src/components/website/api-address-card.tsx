import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Copy, Info, RefreshCw } from 'lucide-react'
import { toast } from 'sonner'
import { Callout } from '@/components/callout'
import { ConfirmModal } from '@/components/confirm-modal'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import { api } from '@/lib/api'
import type { Website, WebsiteResponse } from '@/lib/api-types'
import { copyText } from '@/lib/clipboard'
import { queryKeys } from '@/lib/query-keys'

/**
 * The API base address for the site's developer (the store key in it names the shop and is no secret), and «ساخت کلید
 * جدید» to retire the old address — asked first, since the site loses the API until it switches.
 */
export function ApiAddressCard({ website }: { website: Website }) {
  const queryClient = useQueryClient()
  const [asking, setAsking] = useState(false)
  const rotate = useMutation({
    mutationFn: () => api.post('/website/key'),
    meta: { quiet: true },
    onSuccess: (result) => {
      queryClient.setQueryData<WebsiteResponse>(queryKeys.website, result)
      setAsking(false)
      toast.success('کلید جدید ساخته شد؛ آدرس تازه را به وب‌سایت بدهید')
    },
    // With no answer the key may have changed all the same: the address is read again, never left showing a dead one.
    onError: () => void queryClient.invalidateQueries({ queryKey: queryKeys.website }),
  })

  return (
    <Card>
      <CardHeader className="pb-4">
        <CardHeading>
          <CardTitle className="text-heading">آدرس API</CardTitle>
          <CardDescription>این آدرس را به برنامه‌نویس وب‌سایت بدهید؛ همه مسیرهای API زیر آن است.</CardDescription>
        </CardHeading>
      </CardHeader>

      <CardContent className="grid gap-5 pb-5">
        <div className="flex items-center gap-2 rounded-lg border border-border bg-fill p-2 ps-3">
          <span dir="ltr" className="min-w-0 flex-1 text-footnote break-all select-all">
            {website.base_url}
          </span>
          <Button size="sm" variant="secondary" icon={Copy} onClick={() => void copyText(website.base_url, 'آدرس API کپی شد')}>
            کپی
          </Button>
        </div>

        <div className="flex flex-wrap items-end justify-between gap-3">
          <div className="grid gap-0.5">
            <span className="text-footnote text-muted-foreground">کلید فروشگاه</span>
            <code dir="ltr" className="w-fit text-body">
              {website.key}
            </code>
            <span className="text-footnote text-muted-foreground">فروشگاه را در آدرس مشخص می‌کند و رمز نیست.</span>
          </div>
          <Button
            variant="danger-outline"
            size="sm"
            icon={RefreshCw}
            onClick={() => {
              rotate.reset()
              setAsking(true)
            }}
          >
            ساخت کلید جدید
          </Button>
        </div>

        <Callout tone="info" icon={Info}>
          وب‌سایت درخواست‌هایش را به همین آدرس می‌فرستد؛ برای مشتری واردشده، توکنی را که ورودش برگردانده در هدر <code dir="ltr">Authorization: Bearer …</code> می‌گذارد.
        </Callout>
      </CardContent>

      <ConfirmModal
        open={asking}
        onClose={() => setAsking(false)}
        title="ساخت کلید جدید"
        confirmLabel="ساخت کلید جدید"
        destructive
        pending={rotate.isPending}
        failure={rotate.error}
        onConfirm={() => rotate.mutate()}
      >
        آدرس API فعلی بلافاصله از کار می‌افتد و وب‌سایت باید آدرس جدید را بگیرد.
      </ConfirmModal>
    </Card>
  )
}
