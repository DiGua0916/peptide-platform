# 店铺收件箱（peptide-core 0.34.28 + peptide-hq 0.5.7，分支 claude/store-inbox）

所有者 2026-12-02：「做一个后台收件箱」。起因：李军店 sarnovea.com 当天开通了 Cloudflare 收信，orders@ 转到 Gmail，但在 Gmail 里回复发件人是个人邮箱。

## 怎么进来
顾客 → Cloudflare Email Routing（店铺域名 MX）→ Email Worker（代码由店铺后台「邮件 → 收件箱 → 收件设置」生成，带本店密钥）
→ 先 `message.forward()` 到店主邮箱（可选）→ 再把原始邮件 POST 到 `{顾客看到的域名}/wp-admin/admin-ajax.php?action=pc_inbox_receive`（0.34.29 起；`/wp-json/peptide/v1/inbox/receive` 还在，验签和入库是同一段代码）。
签名：`HMAC-SHA256(密钥, 时间戳 + "\n" + sha256hex(正文))`，头 `X-PC-Inbox-Time` / `X-PC-Inbox-Sign`；超过 10 分钟或签名不对 403。
本店自己的发信地址发来的（新订单 / 取消 / 失败通知）只转发不入库。

## 存什么
表 `{prefix}pc_mail_inbox`（首次用到时建）：发件人、主题、纯文本、经 `wp_kses_post` 的 HTML、附件名和大小（不存内容）、关联订单（主题里的订单号且账单邮箱一致优先，否则该邮箱最近一单）、状态 unread/read/replied/archived。按 Message-ID 去重。保留 365 天。
选项：`pc_inbox_secret`（64 位十六进制，不自动加载）、`pc_inbox_forward`、`pc_inbox_last`。

## 后台
邮件菜单最上面多一项「收件箱」（未读数红点），列表 / 查看 / 直接回复（走原来的 `Mail_Outbox::send_manual`，发件人 orders@店铺域名，带 In-Reply-To）/ 标未读 / 归档；右侧显示订单和与这位顾客的来往。「收件设置」只有管理员能看。

## HQ 0.5.7
`/peptide-hq/v1/mail` 的头白名单加 `In-Reply-To` / `References`（只收单个 `<…>`），回信在顾客邮箱里和原信排在一起。其它不变。

## 验证
- `tests/mail-inbox-pure.php` 51 项（MIME：QP / base64 / GBK / 嵌套 / RFC 2231 附件名 / 烂信；签名；订单号；Worker 代码）全过；相关旧测试 domain-mail-sync 36、mail-domains-sync 27、f5-store-switches 39、experiment-bindings 65 全过。
- Worker 代码在 Node 18（加 webcrypto）里用假邮件跑过：转发、POST、签名和 PHP 算的完全一致。
- 沙盒（文件手工放进 sandbox shop/admin 的 peptide-core，备份在 /srv/vialcove-sandbox/tmp/inbox-backup-*）：真实 HTTPS 送信 200 入库、同一封再送不重复、错签名 / 无签名 403、`<script>` 被去掉、按邮箱认出订单和账号、自己的通知跳过；三个后台页面用管理员身份渲染无报错；回信头里只留下 In-Reply-To / References，注入的 Bcc 被挡。
- 没验证：后台页面的真实浏览器效果（沙盒后台要所有者登录）；真实 Cloudflare Worker（要上线后在 sarnovea.com 上接）。

## 上线后接李军店（sarnovea.com）
1. s0006 后台 → 邮件 → 收件箱 → 收件设置：转发邮箱填 lrenersa646@gmail.com，保存（生成密钥）。
2. Cloudflare（Lrenersa646 账号）→ Workers 和 Pages → 新建 Worker，贴收件设置页给的代码，部署。
3. 电子邮件路由 → 路由规则：orders@sarnovea.com 改成「发送到 Worker」。
4. 自己发一封到 orders@sarnovea.com，看后台收件箱和 Gmail 都到了。
退回：路由规则改回「发送到电子邮件 → lrenersa646@gmail.com」。

## 0.34.29：送信地址改走 admin-ajax（2026-12-03）
0.34.28 上线后在李军店接线时发现：`/wp-json/` 经 Cloudflare 访问一律回空的 404，直连源站是 200。原因是店里的区域路由插件（`wp-regional-layout-optimizer`，不是我们的代码，主站、s0006、s0008、s0010 开着）把 `/wp-json/` 对非顾客访问隐藏了；后台管理地址 `sXXXX.vialcoveresearch.com` 上也一样。Worker 的请求过不去。
没有动那个插件。改法：收件多一个入口 `admin-ajax.php?action=pc_inbox_receive`（未登录也能到，靠签名），`Mail_Inbox::endpoint()` 改成「公开域名 + 这个入口」，所以收件设置页生成的 Worker 代码直接就是能通的地址。6 家店从外网 POST `admin-ajax.php` 都到得了 WordPress（未知 action 回 400 `0`）。
沙盒实测（文件手工放进 sandbox shop，备份在 `/srv/vialcove-sandbox/tmp/inbox-ajax-backup-20261203/`）：签名正确 200 入库；同一封再送回同一个 id；错签名 / 无签名 403；GET 405；老的 REST 入口照常。`tests/mail-inbox-pure.php` 54 项。
