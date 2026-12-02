# Ultipay 收银台接入（2026-11-29）

店主 2026-11-29 提供《Ultipay收银台系统使用说明书 V2.0》和商户后台，要求先对接看看，**只跑主站 s0001，不同步其他站点**。

## 现在到哪一步

| | 状态 |
| --- | --- |
| 代码（**独立插件 peptide-ultipay 0.1.0**） | 已提交并推送。店主 2026-11-29 要求「支付分开，不要叫 panapay，完全分开」，所以原先写在 peptide-panapay 0.5.0 里的那一版已整体回退，panapay 恢复到改动前（逐字节一致），改成独立插件重做 |
| 真实建单 | 已实测通过，拿到真实收银台链接 |
| 回调入口 | 独立插件在沙盒复测通过：17 种报文全部符合预期 |
| 店铺端订单闸门 | 沙盒内进程调真实路由，13 项全部符合预期（含重复记账防护） |
| 生产发布 | **已发布** 2026.11.29-1544（提交 febbd37），15 份副本全部一致，试点店观察 15 分钟通过 |
| 生产 wp-config 放行接口域名 | **已加** api-ckt.ultipay365.com（备份 /root/vialcove-backups/hq-wp-config.before-ultipay-20261129T160530Z） |
| 总后台「Ultipay 收款」页建配置、只授权 s0001 | **已建**，只授权站点 2（s0001），**收款开关是关的** |
| 启用 peptide-ultipay | 生产只在总后台 + s0001 启用（web 和 admin 共用一个库，启用一次即可）。**五个子店保持 inactive**，它们的后台不会出现这个插件 |
| 收单方后台填回调地址 | **已填并保存**（门户回「支付回调地址已保存」）。从站群服务器对生产入口实测：无 token → 401、正确 token + 未知订单号 → 404，响应头 `server: nginx` 没有 cf-* ，**没有被 Cloudflare 挡** |
| 上传商户公钥（开 Ed25519 验签） | **没做**，要等第一笔真实回调收到之后再开（见上线顺序第 7 步） |
| 真实建单 | **通的**。s0001 订单 11928 → 引用 11928-3 → 收单方订单 8792，拿到 link.reevol.com 的收银台链接，门户里是「待付款」 |
| 真实付款（试单） | **全链路通了**。Mastercard 付掉 $1 → 回调到总后台 → 订单 11928 变 completed |

## 生产现状（2026-11-29 16:10 UTC）

发布 **2026.11.29-1544**，提交 `febbd37`，15 份副本清单哈希全部一致，用时 1192 秒。因为这次顺带把主线上已合未发的 `peptide-core` 0.34.20 → 0.34.25（含结账邮编 pattern）和 `peptide-hq` 0.5.5 → 0.5.6 一起带上了，走的是 `--full`：试点店 s0001 先换、观察 15 分钟再铺其余店。每一家的「收款回写」探测都 PASS，模板和总后台也过了。

发布后核对：

- s0001 结账页上顾客能选的还是原来那两个（`pc_panapay_68fd…` Credit card、`pc_panapay_98ad…` WALLET）。`vc_ultipay` 是 `enabled=no available=false`，不会出现在结账页。
- 五个子店：插件 inactive，Ultipay 付款方式数 0。
- 站群 php-error.log 里 15:44 之后没有新的致命错误（唯一的 6 条是 11-09/11-10 的 WooCommerce billing email 旧错，和本次无关）；总后台同样没有。grep ultipay 为 0 条。
- 总后台定时任务 `vc_ultipay_relay` 已排程；四条路由（policy / session / session/status / notify）都注册上了；「Ultipay 收款」页面能正常渲染。
- 发布工具自己留了一张验收单在 s0001：店内编号 **11927**，11399 分，付款方式 `pc_panapay_68fd…`，状态待付款。这是 `release.py` 的生产验收流程故意留下的，不是 Ultipay 的单。

**现在还差什么才能真正收款**

1. **结账页上这个付款方式叫什么名字。** 现在存的是默认值 `Credit card`，而 s0001 上已经有一个启用中的付款方式也叫 `Credit card`（panapay 的卡通道）。两个同名选项并排出现会让买家选错，所以改名之前不要开收款。
2. 改好名字后把收款开关打开，在 s0001 下一笔 $1 真实订单跑通：建单拿到 link.reevol.com 的链接 → 付款 → 回调到达总后台 → 订单变已付款 → 收单方「交易结算」里能看到这一笔。
3. 确认回调能收到之后再开 Ed25519：先把平台公钥填进「Ultipay 收款」保存，**再**去收单方后台「我的商户 → Ed25519 签名」保存商户公钥。顺序反了，回调会变成 `{data, sign}` 而我们这边还按明文解析。

**怎么立刻停掉**：总后台 → Ultipay 收款 → 取消「开启 Ultipay 收款」→ 保存。授权店铺的结账页会在 60 秒内不再出现它（展示策略缓存 60 秒）。要连回调一起停就把回调地址在收单方后台清空——但在途订单的结果也会收不到，所以先确认没有在途付款。

## 开收款与第一笔真实建单（2026-11-30 00:30 服务器时间）

名字定为 **GoodCard**（店主 2026-11-29 定）。s0001 结账页现在是三个：`Credit card`（panapay 卡）、`WALLET`（panapay 钱包）、`GoodCard`（Ultipay）。五个子店仍然只有前两个。

**第一次真实建单连踩两个同类 bug，都在发 HTTP 之前就失败，没有资金风险：**

1. **0.1.2** — `Client::body()` 读 `billing_firstname` / `billing_address_1` / `billing_country` 这一套带前缀的字段名（另一套协议的），而本插件 `Hub::payload()` 给的是不带前缀的 `firstname` / `address_1` / `country`。地址五项全空，`country` 为空触发「缺必填项就不发」。
2. **0.1.3** — 同一类的第二层：`Client::body()` 读 `$config['mchid']`，而 `Settings::load()` 给的是 `merchant_id`。

**根因**：从 panapay 移植代码时没有逐个核对字段名和配置键，而移植过来的测试夹具用的是同一套错名字，所以 92 项单元测试全绿也没拦住。排查第一次慢，是因为 `body()` 返回 null 时直接 return、诊断是空数组。

**已经补上的防线**：`body()` 缺必填项时把缺哪几个写进诊断（0.1.3 的问题就是靠它一眼看出来的）；测试夹具改用真实的字段名和配置键；加了两条回归——地址五项必须真的出现在请求体里、只给旧键 `mchid` 时必须不发请求且诊断写明缺 `merchant_id`。另外把整个插件读到的 12 个配置键和 `Settings::load()` 提供的逐个对过，现在完全一致。

**0.1.3 生产发布**：2026.11.29-1626，提交 `7e479a1`，15 份副本一致，227 秒（只有本插件一个组件变，走 `--fast`）。

**第一笔真实建单（通）**：s0001 订单 11928 → 支付引用 `11928-3` → 收单方订单 **8792**，Checkout ID `6b0c532d68329dc9dbf924c5`，收银台在 `link.reevol.com`，耗时 3.4 秒。总后台记录 `state=created`、`note=已建请款`、冻结商户号正确、`test_mode=0`、待回写 0 需核对 0。收单方门户里这一笔是「待付款」。

**还差**：有人用真卡付掉这 1 美元，才能验证回调到达 → 订单变已付款 → 收单方「交易结算」对账。付通之后再开 Ed25519 验签（先填平台公钥保存，再去收单方后台保存商户公钥）。

**留在 s0001 的试单**：11928（$1，GoodCard，待付款，就是这一笔）、11927 和 11929（各 113.99 美元，panapay，待付款，是 `release.py` 生产验收流程自己留的，不是 Ultipay 的单）。

## 第一笔真实付款跑通（2026-11-30 02:13 服务器时间）

店主用 Mastercard 付掉了订单 11928 的 $1.00（收据发到 test@vialcovepeptides.com）。

**收单方那边**：`charge.buyer.succeeded` 和 `payout.ready` 两条回调都在 18:00:2x 到达总后台。金额、币种、商户号逐项核对通过 → 记一条 `SUCCEEDED`；**`payout.ready` 只记录，没有再记一次收款**（事件表始终只有 1 条 SUCCEEDED，`unique_tx` / `unique_order` 都在，需核对 0）。设计意图在生产上第一次得到验证。

**但回写店铺卡了四次**，报 `store_unavailable`。根因不是网络：

店铺那端 `wp-regional-layout-optimizer` 的边缘路由有一份 REST 白名单

```php
#^/(?:pc-panapay|stealth-capi|peptide-[a-z0-9_-]+|peptide/v1/hq)(?:/|$)#i
```

名单外的 REST **一律 404 空响应**（注释写明是防公开商品/文章接口泄漏，连 `wp/v2` 和 `/wp-json` 索引都挡）。原命名空间 `vc-ultipay` 不在名单里，请求根本到不了 WordPress —— 所以 `wp eval` 里路由注册着、HTTP 上却 404。

定位过程：panapay 同类路由 200/401 而我的 404 → 核心 `wp/v2` 也 404 → 说明是白名单而不是插件没加载 → 顺着 nginx、peptide-core 的 `Management_Host::machine_route()`、stealth-bridge 的 `Safe_Shield::maybe_render_white_page()` 一路排除，最后在边缘路由里找到这条正则。

**修法（0.1.4）**：改自己的命名空间，`vc-ultipay/v1` → `peptide-ultipay/v1`，被白名单的 `peptide-*` 天然覆盖，六个店一起生效。只改 `Protocol::NS` 一个常量。

> 没有去动那三份名单中的任何一份。它们都是安全名单（防 REST 泄漏、防非管理域名访问、合规白页），为了接一个支付去放宽它们不划算；而且改了要跟着发 peptide-core 或合规组件，影响面比改我自己大得多。

**改完的结果**：新路由在店铺上返回 401（到达处理器、拒绝未签名）而不是 404；手动触发一次投递 → `delivered` / `paid`；订单 11928 变成 **completed**、`is_paid=true`、`transaction_id` = Checkout ID `6b0c532d68329dc9dbf924c5`、付款时间已写、WooCommerce 的下单和完成邮件都发了。待回写 0、需核对 0。

**收单方后台的回调地址已跟着更新**（token 不变，只有路径变），保存成功。从站群服务器实测新入口：无 token → 401，正确 token + 未知订单号 → 404，`server: nginx` 无 cf-*。

### 这一轮踩的三个坑（都是同一个根因）

从 panapay 移植代码时没有逐个核对**字段名、配置键、命名空间**，而移植来的测试夹具用的是同一套旧名字，所以单元测试全绿也拦不住：

| 版本 | 坑 | 后果 |
| --- | --- | --- |
| 0.1.2 | `body()` 读 `billing_*`，实际是不带前缀的 `firstname` / `address_1` / `country` | 每笔建单在发 HTTP 前就 failed |
| 0.1.3 | `body()` 读 `$config['mchid']`，实际是 `merchant_id` | 同上 |
| 0.1.4 | REST 命名空间 `vc-ultipay`，不在店铺边缘路由的白名单里 | 回调收得到，但回写不到店铺 |

前两个都在发请求之前就挂，没有资金风险。已补的防线：缺必填项把字段名写进诊断、测试夹具改用真实键名、两条回归测试、全插件 12 个配置键逐个对过。

## 还没做的

1. **Ed25519 验签还没开**（平台公钥留空，回调按明文接收）。现在回调已经验证能收到，可以开了：先把平台公钥填进「Ultipay 收款」保存，**再**去收单方后台「我的商户 → Ed25519 签名」保存商户公钥。顺序反了收不到回调。
2. **收银台体验**：底层是 Stripe，但 Reevol 给的是发票/B2B 风格的页面（Payment Terms / Due Date / Invoice Amount / Reason of Payment），买家要先选"访客继续"、再在卡表单重填姓名和邮编（我们建单时已经传过 `legal_name` 和 `zip_code`），付完还不跳回店铺。建议找对接人谈四条：开 Apple Pay / Google Pay、预填姓名邮编、去掉访客那一屏、付完能不能跳回。
3. **T+1 对账接口**没接。
4. **店铺留下的试单**：11928（$1，已付款，就是这一笔）、11932（$0.06，待付款，店主自己下的）、11927 / 11929（各 113.99，panapay，`release.py` 的验收单）。
5. **测试券 `07080900`**：percent 99.99%、无使用次数上限、无到期，目前在生产站启用中。

## 商户信息（从商户后台读到）

| 项 | 值 |
| --- | --- |
| 商户 ID | `MCH-2026AT7S1G0J` |
| 商户名称 | 行善科技贸易有限公司 |
| 代理标识 | MJ |
| 登录账号 | digua（管理员，ACTIVE） |
| API_KEY | 已生成（35 位，只用于 T+1 对账接口；本轮没有接对账，也没有抄出密钥） |
| 单笔手续费（参考） | 30 分 = $0.30 |
| 手续费率（参考） | 1500/10000 = 15% |
| 平台公钥 | `ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIMa74Tmdq17rw17shaC6gNO2G/KK/WaA6yJAD7gf6AY2` |
| 商户公钥 | **未上传** → 回调目前是明文 JSON，不验签 |
| 支付回调地址 | **空** |

页面自己写了那两项费率「仅作下级底线标准，不参与结算计算」，真实费率看「交易结算」的逐笔明细。15% 这个数要跟上游对一遍，不要拿它算毛利。

## 三个主机不是一个主机（本次最大的坑）

说明书里的 cURL 示例把接口写在门户地址上，那是错的：

| 用途 | 主机 |
| --- | --- |
| 接口（建单、对账） | `api-ckt.ultipay365.com` |
| 商户门户、补登记页 | `ckt.ultipay365.com` |
| 收银台（买家付款页） | `link.reevol.com` |

在 `ckt.ultipay365.com` 上 POST `/api/public/checkouts` 一律 **405**（nginx 把它当静态站点，GET 反而返回门户的 index.html）。真实接口是门户前端自己打的 `https://api-ckt.ultipay365.com/api`，从门户 JS bundle 里读出来的。

实测正常返回：

```
{"order_id":8790,"status":"AWAITING_PAYMENT","need_registration":false,
 "redirect_url":"https://link.reevol.com/reevol/meiji/697340","message":"支付链接生成成功"}
```

- 重复商户订单号 → **400** `{"detail":"重复订单：该商户订单号已存在"}`（不是 409，而且请款其实已经存在，所以代码里 400 一律按 unknown 处理，不放掉订单占用）
- 入参校验失败 → **422** + `detail` 列表（只有这种才判定没建单）

本次实测在收单方门户里留下 1 笔 `VCTEST-20261129-150120`（$1.00，order_id 8790，未支付）和两笔被拒的请求。没有任何资金变动，也没有输入过卡号。

## 落地方式（2026-11-29 按店主要求改过）

**独立插件 `peptide-ultipay`，和 `peptide-panapay` 完全分开**：自己的命名空间 `VialCove\Ultipay`、自己的选项、自己的三张表、自己的 REST 命名空间 `vc-ultipay/v1`、自己的总后台页面「Ultipay 收款」、自己的付款方式 `vc_ultipay`。两个插件不互相调用、不共用常量或选项，停掉一个不影响另一个。panapay 已经恢复到改动前的状态，逐字节一致。

共同依赖只有平台级设施：`\PeptideCore\Hq_Connector`（店铺的总后台连接身份）、`\PeptideHq\Sites` / `Site_Urls`（店铺名单和地址）、`\PeptideHq\Alerts`（提醒，可选）。连接密钥两套都会用，但签名串前缀不同（`vc-ultipay-v1`），一套协议的签名不可能在另一套上通过。

结构仍然是中心化的：总后台保存商户配置、建请款、收回调、签名回写店铺；店铺拿不到任何商户参数。

为什么不在 s0001 装独立插件：

- 店铺前台在 Cloudflare 后面，Bot Fight Mode 挡过服务器回调；店铺域名还会换（11-17 换域名事故），收单方那边存的旧回调地址不会跟着改，回调一哑我们又**没有查单接口**兜底。
- 独立插件要把商户号和密钥放进店铺代码，六个店一套代码，很容易被同步出去。
- 支付中心本来就支持「取消全部店铺、只指定某店」，正好满足只跑主站。

代码会随发布进到全部六个店和总后台（一套代码），但**配置只授权 s0001，其他店的结账页不会出现它**。

细节见 `wp-content/plugins/peptide-ultipay/README.md`。

## 这套协议本身的限制（不是实现偷懒）

1. **没有查单接口。** 文档只有建单、回调、T+1 对账。回调丢了只能等第二天对账或人工进门户看，程序查不了。所以回调入口必须一直可达。
2. **没有返回地址。** 请款接口里没有 return_url 这个字段。顾客付完留在 `link.reevol.com`，不会跳回店铺；订单只认回调。店铺侧待付款页照常工作，但顾客看不到本站的收款成功页。**这一条对 Facebook 移动端流量的转化有实际影响，建议问收单方有没有未写进文档的返回地址参数。**
3. **退款回调不带本次退款金额。** 多次部分退款可能同单号同状态，只按「订单号＋状态」去重会漏。所以代码只记录并开提醒，不自动改订单。
4. **只有生产环境，没有沙盒。** 建单不扣钱，可以安全联调；验证付款必须一笔真实小额订单。本项目的服务器沙盒也帮不上建单这一段——`mu-plugins/000-server-sandbox-guard.php` 故意拦掉所有对外 HTTP，沙盒里只能验回调入口。

## 上线顺序（顺序不能颠倒）

1. 生产发布 peptide-ultipay 0.1.0（`vc-release go --fast --note … --owner-confirmed`，要店主当次确认）。发布工具的组件名单已经加好这个插件（`manifest.py`、`prepare_release.py`、`release.py`、`release_agent.sh`、`inventory/drift.py`、`inventory/collect.sh`、`provisioning/plugins.py`、`sandbox/refresh.sh`）。
2. 总后台 `wp-config.php` 的 `WP_ACCESSIBLE_HOSTS` 追加 `api-ckt.ultipay365.com`，原文件备份到 `/root/vialcove-backups/`，改完 `php -l`。不加这一条，建单在发请求前就被 `WP_HTTP_BLOCK_EXTERNAL` 拦掉，诊断里显示「本地策略已阻止该地址」。
3. 总后台和六个店各自启用插件：`wp plugin activate peptide-ultipay`（发布只换文件，不会自动启用）。总后台首次启用会建三张表。
4. 总后台 → Ultipay 收款，填：
   - 网关地址 `https://api-ckt.ultipay365.com`
   - 商户号 `MCH-2026AT7S1G0J`
   - 可信收银台域名 `link.reevol.com`（必填，否则建单成功但付款会话判为未确认）
   - 平台公钥**先留空**
   - 取消「全部已接入店铺」，只勾 s0001（站点 id = 2）
   - 保存后页面上会生成「支付回调地址」，整条复制走（含 `t=` 参数）
5. 收单方后台 → 支付回调，填上一步那条地址，保存。
6. 真实小额试单（$1，只在 s0001），确认：建单拿到链接 → 付款 → 回调到达 → 订单变已付款 → 「交易结算」里能看到这一笔。
7. 确认回调能收之后再开验签：先把平台公钥填进「Ultipay 收款」保存（接收端就绪），**再**去收单方后台「我的商户 → Ed25519 签名」保存商户公钥。顺序反了，回调会变成 `{data, sign}` 而我们还按明文解析，收不到。
8. 再试一笔，确认验签通过。

第 7 步的顺序是文档明确要求的：「先让接收端支持 {data, sign}，通过后再保存商户公钥」。

## 验收记录（实际跑过的）

- `tests/signature-pure.php` 32 项通过：OpenSSH 单行和 PEM 公钥解析、截断与多余尾巴的 blob 一律拒掉、base64 / base64url / 十六进制签名解码、改一个字节就验不过、换公钥验不过、data 原始子串在各种排列下都能正确切出，并验证「重新编码后验不过」。
- `tests/client-response-pure.php` 53 项通过：端点、请求头、不跟跳转、只发一次；请求体字段按文档且不含 return_url / notify_url / sign；缺字段的七种返回一律 unknown 且不泄露地址；400 重复订单按 unknown、422 才算 failed；本地策略和非法网关在发请求前就拦住；顾客编号稳定、跨店不同、不含邮箱。
- 新插件 30 个 PHP 文件 `php -l` 通过，`assets/checkout.js` `node --check` 通过。
- panapay 回退后与改动前基线逐字节一致（`git diff` 为空）。
- 沙盒发布 2026.11.29-ultipay-sb3：3 份副本清单哈希一致，critical-path 通过 54、失败 0、跳过 3。总后台和店铺启用后自动建出三张表，唯一索引齐全。
- 沙盒回调入口 17 种报文全部符合预期（401/400/404/413 各种拒收 + 成功 + 重放 + payout.ready + 两种退款）。事后核对事件表只有 1 条 SUCCEEDED（`unique_tx`、`unique_order` 都在），重放和 payout.ready 没有再记收款，两条退款各记成 review 不进投递队列；logs 表 10 条覆盖每种拒收原因；三类提醒都开了。
- 沙盒店铺端订单闸门 13 项全部符合预期：传输签名不对 401、内层签名不对 400、金额或币种不符 review 且留备注不记账、订单不存在 409、支付引用过期 review、正常结果 paid（订单 completed、transaction_id 落上 Checkout ID）、同一事件重投幂等 paid 且付款时间不被覆盖、另一个事件抢同一订单 review 且订单留「已经由另一条支付结果确认过」的备注。
- 联调用的订单、总后台记录和提醒事后都已清理，attempts 表归零。
- **店铺 → 总后台的 HTTP 这一段在沙盒里跑不了**：沙盒三个域名在 /etc/hosts 里指向 127.0.0.1，连接用的是 reject_unsafe_urls（拒回环和内网），请求在发出前就被判为无效地址；现有的 panapay 连接器有同样限制。没有为了让测试过去而放宽这个设置——生产的总后台是公网地址，设置本身是对的。沙盒里验证到的是：网关注册成功、支付引用和订单 meta 正确、总后台不可达时返回 unknown 且不标已付款、不放掉订单占用。

**没有验收的**：店铺 → 总后台的真实 HTTP（沙盒跑不了，见上）、顾客在浏览器里走完整结账、真实付款、真实回调的实际字段名和签名编码、正式结算、T+1 对账接口（本轮没接）。

## 还没做、需要店主定的

1. 结账页上这个付款方式叫什么名字（现有的叫 Credit card 和 WALLET）。
2. 怎么试单。建议 s0001 一笔 $1 真实订单。没有沙盒，试单就是真扣钱。
3. 15% + $0.30 这个参考费率跟上游对过没有。
4. 顾客付完不跳回店铺这件事接受不接受；要不要问收单方有没有返回地址参数。
5. T+1 对账要不要接（`GET api-ckt.ultipay365.com/api/open/statements?date=`，用 API_KEY，按 `items[].id` 幂等入库）。本轮没做。

## 内嵌收银台（2026-11-29 查证）

店主问收单方有没有内嵌支付。查了三处，结论是**有，但要他们给 SDK**。

### 查到了什么

1. **说明书里一个字都没提内嵌。** 全文只有跳转模型：「JSON 方式适合由服务端创建请款，再由商户网站引导买家进入支付页面」「取得 redirect_url 后引导买家打开」。但末尾参考资料引用了一份《Ultipay 独立站接入指南》——我们手上没有，内嵌很可能写在那里面。

2. **收银台页面技术上完全可以被 iframe 嵌入。** `app.reevol.com` 和 `link.reevol.com` 都是 S3 静态站，响应头里没有 `X-Frame-Options`，也没有 `Content-Security-Policy: frame-ancestors`。实测：把 11932 那条还没付的 $0.06 请款链接放进 `https://example.com` 页面上的 iframe，页面正常渲染出来（订单摘要、币种、账单信息都在）。

3. **他们前端代码里本来就有完整的内嵌支持。** `index-0.0.600.js` 里：
   - 上下文里有 `isEmbedded: !!(sdk?.type)`、`sdkType: sdk?.type`、`isPopup: sdk?.type === "modal" && !sdk?.fullscreen`
   - 内嵌时页面加 `p3-checkout-page--embedded`，头部出现关闭按钮；`window.parent !== window` 时还有一个 `p3-page__close`
   - 向 `window.parent` 发 `postMessage(JSON.stringify({type:"confirm", payload}), "*")` 和 `{type:"close", payload}`
   - SDK 参数白名单：`type`、`fullscreen`、`debug`、`skipSuccessUponConfirmation`、`checkout`、`payer` 都是 allowed，**`skipAuth` 是 blocked**
   - 请款链接的 token 里本来就写着 `"modalVariant":"modal-v3"`

4. **但 SDK 拿不到。** npm 上搜不到 reevol / ultipay 的包；在 URL 上直接加 `&type=modal&debug=true` 实测**不生效**（页面没有 `--embedded` 类，没有关闭按钮）。所以内嵌模式不是靠查询参数开的，得用他们自己的 SDK。

### 内嵌能换来什么

- 顾客不跳站，留在我们的结账页弹层里付款。对 Facebook 流量这条最值钱——现在跳走就掉转化，而且没有 return_url 跳不回来。
- 付款成功前端立刻知道（`confirm` 消息），可以马上跳谢谢页、打 Purchase 像素和 CAPI，不用等回调。
- 顾客关掉弹层 = 放弃付款，我们当场能挽回（换支付方式 / 留在购物车）；现在跳走了就彻底失联。
- `payer` 参数有可能预填付款人信息，省掉顾客重填姓名和邮编。

**不变的**：钱和订单状态仍然以服务端回调为准，`postMessage` 只能用来改页面，绝不能拿来标已付款。`skipAuth` 被 blocked，说明「登录/访客」那一行不是我们能关的，得他们改。（2026-12-02 复核 bundle 0.0.602：登录卡片 `fht()` 只在没有 `auth` 对象时才直接进访客表单，而没有 `auth` 只发生在 `skipAuth` / `skipAuthProvider`；`canPayAsGuest` 写死为 true。token 里的 `signupRequired: true` / `loginMode: "disabled"` / `guestPortal: true` 这三个名字在收银台脚本里一次都没出现，页面不读它们。）

### 要问对接人的

1. 给内嵌 SDK：JS 地址或 npm 包名 + 版本，加初始化参数文档。
2. `type` 有哪些取值？除了弹层，支不支持 inline 直接嵌在页面里。
3. SDK 是怎么告诉收银台它在内嵌模式的？URL 上加 `type=modal` 不生效。
4. `payer` 能不能预填付款人姓名 / 地址 / 邮编。
5. 「Sign in / continue as a guest」那一行能不能去掉：给我们放开 `skipAuth`（现在是 blocked），或者让独立收银台页直接进访客模式。
6. 内嵌模式下 `confirm` 消息的 payload 有哪些字段，能不能拿到 Checkout ID 用来对单。
7. 把《Ultipay 独立站接入指南》给我们一份。

**2026-12-02 补充：二次登录这一步的确切原因，以及最省事的要求。**

- 我们的 token 里是 `loginMode: "disabled"`、`signupRequired: true`、`modalVariant: "modal-v3"`。
- 他们有三版收银台页面都还在线上：`/v1/checkout`（0.0.2812）、`/v1/checkout-v2`（0.0.633）、`/v1/checkout-v3`（0.0.602）。
- **v2 认 `loginMode`**：`Vv = (loginMode, sdk, signupRequired, skipAuthProvider) => skipAuthProvider ? Disabled : loginMode || (...)`，为 `disabled` 时不挂登录组件，取到订单后直接进 `currency` / `select-payment`。
- **v3 不认**：脚本里没有 `loginMode` / `signupRequired` 这两个名字；登录卡片只在 SDK 的 `skipAuth`（标了 blocked）时才不显示，`canPayAsGuest` 写死 true。所以 v3 上顾客必须点 continue as a guest、填姓名邮箱，付款方式才解锁。
- **用哪一版是他们服务器定的**：v1 / v2 取到订单后看 `resolvedCheckoutVariant`，是 `checkout-v3` 就 `location.replace` 过去。实测拿 12012 的 token 打开 `/v1/checkout-v2?t=…`，立刻被转回 v3。我们这边换不了。
- SDK 文档在 `docs.40seas.com`，有密码（跳 `/password`）；npm 上没有公开的包。

给对接人的要求，按他们改起来的难度从小到大：

1. 把我们商户（Meiji）的收银台版本从 `checkout-v3` 切回 `checkout-v2`（就是 `resolvedCheckoutVariant` 那个设置）。v2 认我们已有的 `loginMode: disabled`，顾客不用再登录或填访客信息。
2. 或者让 v3 也认 `loginMode: disabled`：直接进访客模式，付款人姓名和邮箱用我们建单时传的 `firstname` / `lastname` / `email`。
3. 或者给 SDK 和 `docs.40seas.com` 的密码，并对我们放开 `skipAuth`、`payer` 预填。

**测试卡（所有者 12-02 问）：现在没有。**

- 我们的付款链接都是正式环境（token 里 `environment: "live"`）。测试卡号只在收单方的测试环境里有效，在正式环境会被直接拒付，所以现在每一笔成功的付款都是真钱。
- 说明书里没有测试卡、也没有沙盒；只写了「用经授权的测试流程验证」「生产环境试单需先取得授权」。也就是说试单要先跟他们打招呼。
- 但他们的收银台平台本身分 `sandbox` / `live` 两种环境（脚本里有这个枚举），所以可以问对接人要：**测试商户号 + 它自己的回调地址 + 测试卡**。拿到之后，把我们的沙盒接到测试商户上（总后台已有「测试商户」开关；沙盒保护要放行收单方接口和这个付款方式），沙盒才能不花钱跑完整流程。

**12-02 晚些时候：所有者拿到了测试卡号（`~/Desktop/测试.md`，原文档的 2.6 节），问能不能用。结论：卡是对的，但现在还用不上。**

- 这批卡号就是卡处理方（Stripe）公开的测试卡：三张成功卡（Visa / Mastercard / Amex），三张失败卡（余额不足、CVC 不对、卡号无效）。说明底层确实是 Stripe，而且测试环境里能模拟失败场景。
- 它们只在**测试环境建出来的付款链接**上有效。我们的系统现在只有生产接口地址和生产商户号，建出来的链接是 `environment: "live"`，在这种链接上刷测试卡只会被拒付。请款接口本身没有「测试」参数（表单 / JSON 两种都没有），所以不是我们这边加个开关的事。
- 接入指南（`~/Desktop/ultipay-API.md`，12-01 版，就是之前要的那份）「环境与接入端点」只列了生产（门户 `ckt.ultipay365.com`、接口 `api-ckt.ultipay365.com/api`），并写着「本地开发联调时请替换为对应测试地址」——有测试地址，但文档里没给。按常见命名试了 134 个 `ultipay365.com` 子域名，只有生产这两个能解析。
- **还缺三样，要问对接人**：① 测试环境的接口地址和门户地址；② 测试商户号（或者测试门户怎么注册）；③ 测试环境的支付回调在哪里配。
- 拿到之后接沙盒，不碰生产：沙盒总后台填测试接口地址和测试商户号、勾「测试商户」；沙盒保护文件放行这个付款方式和收单方的测试接口地址（只通到测试环境，不会有真实扣款，但这是保护文件，要所有者点头）；把沙盒总后台的回调地址填进测试门户，并让这一个地址能从外面访问。之后沙盒就能用测试卡把 下单 → 内嵌页 → 付款 → 回调 → 收款成功页 完整跑一遍，失败卡也能看顾客看到什么。
- 顺带：这版指南多了**订单查询接口** `POST /api/public/orders/query`（要先在门户上传商户公钥，请求用商户 Ed25519 私钥签名）。插件 README 里「没有查单接口」那条已经过时，还没接；回调事件仍然只有成功和退款，没有失败事件。
8. 顺带：Apple Pay / Google Pay 能不能开。

## 内嵌实测（2026-12-01 14:02–14:05 UTC，s0001 生产）

上一节是读代码推出来的结论。这次在生产 s0001 上真的跑了一遍，结论要改一条：**不等他们的 SDK，我们自己用 iframe 就能做成「不跳站」。**

### 先修了一个配置错误

总后台「Ultipay 收款」的授权店铺当时是 **站点 13（s0007 阳）**，而 `peptide-ultipay` 只在 s0001 装了（五个子店 inactive）。等于这条通道**谁都用不上**：s0007 没插件，s0001 没授权。

改成只授权**站点 2（s0001）**，`enabled=yes`，其余字段一个没动（revision 3 → 4，走 `Settings::save()`，没有直接写库）。改完 s0001 上 `vc_ultipay`：`enabled=yes available=true title=GoodCard`，结账页重新出现三个选项。

> **这是一次顾客可见的生产变更。** 要关掉：总后台 → Ultipay 收款 → 取消「开启 Ultipay 收款」→ 保存，60 秒内生效。

### 真实建单

s0001 订单 **12012**（$1.00，GoodCard，pending，只有一条 fee，不含商品、不减库存，备注已写「内部测试，勿发货」）→ 引用 `12012-1` → 收单方 `ref u-2-12012-1`，`state=created`、`test_mode=0`、`已建请款`，收银台链接 `https://link.reevol.com/reevol/meiji/731521`。

链路：`link.reevol.com`（S3 上的 301）→ `app.reevol.com/v1/checkout-v3?t=<JWT>`。响应头**没有** `X-Frame-Options`，**没有** `Content-Security-Policy`。

### iframe 实测通过（关键结论）

在 `https://www.vialcovepeptides.com/` 页面上注入 iframe 指向上面那个收银台地址，**整条付款流程在我们域名下完整跑通**：

| 步骤 | 独立页 | 嵌在我们站内 |
| --- | --- | --- |
| 页面渲染 | ✅ | ✅ |
| 「continue as a guest」 | ✅ | ✅ 可点 |
| 填姓名 / 邮箱 → Continue | ✅ | ✅ 可输入可提交 |
| 展开 Credit or Debit Card | ✅ | ✅ |
| 卡表单（Stripe Elements，**再嵌一层** iframe） | ✅ | ✅ 正常渲染 |
| 控制台报错 | — | **0 条** |

地址栏全程是 `www.vialcovepeptides.com`。**没有输入过任何卡号**，这一笔还是未支付。

### 他们的「内嵌」到底是什么——这次有定论

反编译 `index-0.0.602.js`，找到入口函数：

```js
function vmt(){ const t = new URLSearchParams(window.location.search).get("t") ?? "";
  return jsx(hmt, { token: t, datadogConfig: gmt }); }
document.getElementById("root") && createRoot(root).render(<StrictMode><vmt/></StrictMode>);
```

入口**只读 URL 上的 `t`**，`sdkOptions`、`callbacks`、`theme` 一律不传。而 `isEmbedded: !!(sdkOptions?.type)`。

所以：

1. **URL 上加 `type=modal` 永远不可能生效**——这个页面根本不解析它。上一节的实测现象在这里有了代码层面的解释。
2. 内嵌模式只存在于**另一个宿主页面**里，由他们的 SDK 把 `sdkOptions` 传进去。`postMessage` 的 `confirm` / `close` 回调也只在那条路径上发。
3. **SDK 确实拿不到**：npm 上 `@40seas/checkout`、`@40seas/sdk`、`40seas`、`@reevol/checkout`、`reevol` 全 404；`app.reevol.com` 上 `/sdk.js`、`/v1/sdk.js`、`/v1/checkout-v3/embed.js` 等一律 403。

**顺带挖到上游是谁**：bundle 里写死 `API_URL: "https://api.40seas.com"`。Reevol 是 **40Seas**（B2B 贸易信贷/发票支付）的白标，卡表单是 **Stripe Elements**。页面上的 Payment Terms / Due Date / Invoice Amount / Company Name / Reason of Payment / Direct Debit / Wire Transfer 全是 B2B 发票那一套，**不是给零售买家设计的**。页面还加载了 `startRecording-0.0.602.js`（会话录制），顾客在收银台上的操作他们那边是录的。

所以「他说的内嵌」和「我们理解的内嵌」：**他没骗人，产品里确实有**，但要用得上得他们给 SDK；而我们不等 SDK 也能做到最值钱的那部分。

### 不等 SDK 能做到什么、做不到什么

能做到（靠我们自己的 iframe）：

- 顾客**不跳站**，地址栏全程是我们的域名。
- **知道他是不是真的去付款了**：iframe 的 `load` 事件就是「他确实打开了收银台」，当场打一个埋点；从来没触发过 = 他点完下单就关了。这是第 2 条需求的答案。
- **付完能回来**：我们自己的页面轮询自己的订单状态，一变已付款就跳本站的 thank-you 页（Purchase 像素和 CAPI 照常）。**不需要他们提供 return_url**，这条绕过去了。
- 页面四周是我们的壳：本站 logo、「返回订单」、「付款遇到问题？」的入口。失败的顾客不会再找不到路回来。

做不到（必须他们改）：

- Sign in / continue as a guest 那一行去不掉——页面只在 `skipAuth` 时不显示它，而 `skipAuth` 在他们的参数表里是 `blocked`，独立页也没地方传；token 里的 `loginMode: "disabled"` 页面根本不读。顾客最少要做的是：点 continue as a guest → 填姓名和邮箱。
- 预填付款人姓名 / 邮箱。我们建单时传了 `firstname` / `lastname` / `email`，他们把它塞进了「Company Name」，付款人那一屏还是空的，顾客要重填一遍。
  **2026-12-01 在 bundle 里查到了确切原因**：那一屏的默认值来自 `payerPrefill = ynt(sdkOptions.payer)`，只接受 `{ email, firstName, lastName }` 三个字段，而且**只能从 SDK 的 `sdkOptions` 传**。独立页的入口 `vmt()` 只读地址栏的 `t`，把 `{ token, datadogConfig }` 交给 `hmt`，**根本不传 sdkOptions**，所以这一屏在独立页上永远是空的——地址栏加 `&payer=…` 没用（`s6` 那张参数表里 `payer: "allowed"` 是 SDK 选项名，不是 URL 参数，那行 `Object.keys(s6).filter(...)` 的结果在代码里直接丢掉了）。独立页真正会读的地址栏参数只有 `t`、`debug`、`_ft_*`（功能开关）和 Zyla 回跳那几个。所以这条不是配置问题，**只有两条路：他们给 SDK，或者他们把付款人信息写进 token**。
- `confirm` / `close` 的 postMessage 收不到（没 SDK），所以「顾客关掉弹层 = 放弃」这个即时信号拿不到，只能靠轮询和 iframe 加载与否推断。
- Apple Pay / Google Pay：底层是 Stripe，技术上做得到，但要他们在 40Seas 那边开。**内嵌时还要他们把我们每家店的域名登记进他们的 Stripe 账户**，见文末「Apple Pay / Google Pay（2026-12-02 查证）」。（这一行原来写的「域名验证只在 `app.reevol.com` 上做，不在我们这边」只对跳转方式成立，12-02 更正。）
- 币种选择器和那套 B2B 文案是他们页面上的，改不了。

### 移动端的问题（FB 流量相关）

375px 下，**右边那块 Order Summary 整个跑到付款表单上面**，顾客要先滑过 Payment Terms / Due Date / Invoice Amount / Change Currency / Billing Details 一整屏才看得到付款方式。跳转和内嵌都一样，是他们的响应式顺序。内嵌的好处是我们至少能在 iframe 外面先给一句话和一个明显的下一步。

### 还没做

**内嵌页本身没写代码，也没发布。** 要做的是 `peptide-ultipay` 的一次改动（自己域名下的付款页 + iframe + 订单状态轮询 + 埋点），按本项目的规矩得先在沙盒跑一遍给店主验收，再走 F1 发布。这次只做了实测和取证，没有改任何插件文件，没有往服务器推过文件。

**留在 s0001 的试单**：12012（$1.00，GoodCard，待付款，就是这一笔）。60 分钟未付会被 WooCommerce 自动取消，不用管。

### 要问对接人的（在上一节八条之外补两条）

9. 顾客在收银台上要重填姓名和邮箱。你们前端的付款人那一屏读的是 `sdkOptions.payer`（`{ email, firstName, lastName }`），而 `app.reevol.com/v1/checkout-v3` 这个独立页不传 `sdkOptions`，所以永远是空的。**要么把 embed SDK 给我们**（我们自己传 `payer`），**要么把付款人信息写进你们生成的 token 里**。哪条都行，选一条。
10. 移动端能不能把 Order Summary 放到付款表单**下面**？现在顾客要滑一整屏才看到付款方式。

## Apple Pay / Google Pay（2026-12-02 查证）

店主问这条通道支不支持 Apple Pay / Google Pay。结论：**现在没有。内嵌付款页下 Google Pay 出不来，Apple Pay 要收单方配合才可能出来。**

- **两份对接文档都通读过，都没有提 Apple Pay / Google Pay，也没有「钱包」「支付方式」这类字样或参数**：接入指南（`ultipay-API.md`，715 行）和《Ultipay收银台系统使用说明书 V2.0》（docx，纯文字、没有图片）。请款接口的 13 个字段里没有选付款方式的字段，回调里也没有；买家用什么付是在上游收银台页面上定的。文档里出现的付款工具只有卡：说明书的「卡号后四位」，`测试.md` 的 Visa / Mastercard / American Express 测试卡。（12-02 第一次回答时只查了接入指南，说明书是店主追问后补查的，结论不变。）
- 收银台（`checkout-v3` 0.0.605）给本商户的付款方式只有三项：Credit or Debit Card、Direct Debit（+$2.00）、Wire Transfer。12-02 用 s0001 的 $1 测试单 12016 的收银台链接打开核对，停在访客那一步，没有填任何东西。
- 卡表单是 Stripe Payment Element：`paymentMethodTypes:["card"]`，没有传 `wallets`（Stripe 默认「能显示就显示」），脚本里也没有 Express Checkout / Payment Request 按钮，没有 `applePay` / `googlePay` 字样。所以钱包只可能作为卡表单里多出来的一项出现，前提是收单方的 Stripe 账户开了钱包并登记了域名。他们走 Connect（`getStripeRouting()` 返回 `publishableKey` + `connectedAccount`）；按 Stripe 文档，直连扣款时域名要按每个 connected account 用 API 登记。
- **他们到底开没开，从外面看不到**：Stripe 只在顾客过了访客那一步、点开卡之后才加载。要确认只能过那一步去看（iPhone 上看 Apple Pay），或者直接问他们。
- Stripe 文档对 iframe 的规定（Apple Pay 文档的 Web integration considerations，以及 Register domains for payment methods 的 Using an iframe）：Elements 所在的 iframe 必须和顶层页面同源，写明的唯一例外是 Safari 17+ 且 iframe 带 `allow="payment"`；顶层域名和 iframe 域名不同时，**两个域名都要登记在同一个 Stripe 账户上**。Google Pay 没有写这个例外。
- 我们这边没有挡：付款页的 iframe 已经带 `allow="payment *"`，本站付款页和 `app.reevol.com` 都没有 `Permissions-Policy` 响应头。差的是他们那边登记域名，这等于要把每家店的域名交给他们、挂到他们的 Stripe 账户名下，由店主决定要不要。
- 店里原来的 `WALLET`（panapay 钱包，图标 Apple Pay / Amazon Pay / Klarna / Cash App）没有动，仍然是顾客用钱包付款的入口。

### 12-02 补充：对接人说「除了 PayPal 都可以，让 AI 查一下 Stripe」

查了 Stripe 自己的浏览器脚本（`js.stripe.com/v3`，当天版本）。结论要说得更准：**不是通道不支持，也不是建单接口接错了，是我们的内嵌付款页把钱包挡掉了。** 上面那句「现在没有」只对内嵌页成立。

- Apple Pay 的可用性检查里有一条专门的判断：当前页面和最外层页面不同源时，只有受支持的浏览器（文档写的是 Safari 17+）并且拿得到最外层域名才继续，否则记 `cross_origin_frame_and_browser_not_supported`，不显示。
- 通过之后，向 Apple 询问时用的商户标识是 `merchant.<最外层域名>[.<stripeAccount>].stripe`。**用的是最外层网站的域名，也就是我们店铺的域名**，不是 `app.reevol.com`。域名没登记时脚本自己的提示是 `the current domain (…) is not registered for Apple Pay`。
- 建立 Elements 会话时脚本同时上报 `referrer_host`（`app.reevol.com`）和 `top_level_referrer_host`（我们的店）。和文档那句「顶层域名与 iframe 域名不同时两个都要登记」对得上；Google Pay、Link 这类要登记域名的方式走同一套。脚本里没有专门拦 Google Pay 的 iframe 判断，但文档写明的 iframe 例外只有 Safari 17+，所以 Google Pay 在内嵌里即使登记了域名也要实测才算数。
- 所以：收单方开了钱包的话，**直接打开他们的页面**（不内嵌）钱包应该会出现；嵌在我们店里不会出现，除非把店铺域名登记到他们的 Stripe 账户。
- **没能实测的部分**：他们的页面直接打开时是否真的出现钱包。本机没有装 iOS 模拟器运行时，内置浏览器没有钱包，也读不到 Stripe 返回的会话配置（网络记录只列同源请求）。要一台带钱包的真手机看一眼，或请对接人发截图。
- 登记域名这条路和店主「一店一域名、互不关联」的既定原则有冲突：几家店的域名会挂在同一个 Stripe 账户名下。另外，内嵌时 Stripe 本来就会收到最外层域名（上面的 `top_level_referrer_host`）。
- 我们自己能做的办法：付款页上给钱包顾客一个入口，整页打开收单方结账页（不内嵌），刷卡顾客照旧内嵌。

### 12-02 钱包入口做好了（peptide-ultipay 0.2.7，`391bf3f3` + `7618ddf9`，还没发布）

店主说「加上」。做法和开关见插件 README「钱包入口」。沙盒（`7618ddf9`）里验过的：

- 总后台：存着的配置里没有 `wallet` 这个键，按默认「开」算；下发给店铺的策略带 `wallet: true`；后台页面多了一个勾，排在「嵌在本站付款页里」下面，默认勾着。
- 店铺读开关只读本机缓存，九种情况都对：两份缓存都没有 → 关；只有久的那份 → 按它；短的和久的不一致 → 以短的为准；旧格式策略、缓存坏了、字段不是布尔值 → 关。
- 付款页：开关关时页面里没有钱包块；开关开时有，默认藏着，链接和框里是同一条收银台地址，`target="_blank" rel="noopener"`。
- 手机宽度（375px，安卓 Chrome）：按钮「Pay with Google Pay」露出来，下面三行说明，页面不横向滚动；桌面 Chrome 不露出来。脚本另在模拟环境里跑了八种设备（iPhone 有 / 没有 Apple Pay、接口抛错、内置浏览器没有钱包接口、安卓有 / 没有 PaymentRequest、桌面、开关关）。
- 点按钮：页面提示「付完回到这个标签页」，`/store/pay-opened&via=google` 返回 200。回报路由：`via=apple` 两次 + `via=google` 一次 → 计数 3、备注只留一条；`via=paypal`、`via[]=apple`、不带 `via` → 都算普通的「打开了收银台」；密钥不对 404。
- 付完回来：把页面的定时轮询停掉、在服务器上把测试单标成已付款，页面停在原地不动；触发「回到这个标签页」后马上去了收款成功页。轮询本身另跑了九个场景。
- 沙盒测试单、渲染出来的文件、临时脚本都删了，策略缓存恢复成测试前的样子（空）。

**沙盒验不了、要发布后在真手机上看的**：收单方页面整页打开时是否真的出现 Apple Pay / Google Pay；Facebook / Instagram 内置浏览器里按钮会不会露出来（预计不会，那里一般不给网页用钱包接口）；真 iPhone 上按钮文字是不是「Pay with Apple Pay」。

## 跳转耗时实测（2026-12-02 晚）

店主说「今天测试的时候跳转格外的慢」。从总后台访问日志（`/var/log/nginx/vialcove-hq-access.log`，不带查询串，REST 都显示成 `/index.php`）按建单时刻对出每次「店铺 → 总后台建单」的耗时，这一段包含总后台去问支付方的时间：

| 通道 | 样本 | 耗时 |
| --- | --- | --- |
| 老通道（panapay，Credit card 和 WALLET 一样） | 12-02 当天 20 次 | 中位 0.94 秒，最慢 1.45 秒 |
| 老通道，11-25 至 12-01 | 每天 3–28 次 | 每天中位 0.85–0.94 秒（11-27 有一次 38.5 秒，是孤例） |
| 新通道（Ultipay），全部成功建单 | 12 次 | 1.8–3.2 秒，中位约 2.3 秒 |

- 老通道 12-02 没有变慢。新通道这一段一直比老通道多 1–2 秒，是 Ultipay 建请款接口本身的耗时。
- 新通道之后还要在顾客浏览器里下载收单方的脚本：`index-0.0.605.js` 1.38MB + `vendor-0.0.605.js` 0.62MB，**没有开压缩**（带 `Accept-Encoding: gzip, br` 请求，响应没有 `Content-Encoding`，`Content-Length` 就是原始大小；走的是 CloudFront）。可以请收单方打开压缩。
- 店铺服务器的站点访问日志是关着的（`access_log off`），量不到「点下单」这一个请求的总耗时；PHP 慢请求日志的门槛是 5 秒，12-02 13:30–15:05 UTC 测试期间主站和李军店都没有记录。
- 两家支付方的页面主机当时从美国服务器访问都是通的：老通道付款页主机首字节 0.25–0.46 秒，新通道页面外壳 0.03–0.07 秒。

同时看到的线上状态（12-02 15:05 UTC）：

- 总后台 Ultipay 配置是 **revision 6，授权店铺 `[2, 12]`**——主站又勾上了（11:28 UTC 那次改成只有 12，是 revision 5）。不是这个会话改的，应该是店主测试时在后台页面勾的。主站因此也在用新通道顶替原来的 Credit card。
- 新通道一共有 3 笔付成并回写店铺，都是主站的 $1 测试单：11928（11-29）、12022（12-02 11:02 UTC）、12026（12-02 13:38 UTC）。后两笔走的是内嵌付款页。
- 李军店 12-02 14:16–15:02 UTC 同一个人连下 8 张未付款的单（12046–12049、12051–12054，应为店主测试）。12046 走新通道没付，之后「回头客走原来的付款方式」生效，12047–12049 的 Credit card 走的是老通道；12054 换了邮箱，又是新通道。这是这个开关在生产上第一次真的触发，订单 12046 上有那条备注。

## 收单方结账页脚本把数据发往哪里（2026-12-02 查 0.0.605）

店主问「这个脚本是什么，会不会偷客户信息」。把 `app.reevol.com/v1/checkout-v3/` 当天的 `index`、`vendor`、`startRecording`、`profiler`、`stripe.esm` 五个文件重新下载读了一遍。

- 它们是收单方结账页自己的程序（`index` 是他们的业务代码，`vendor` 是通用组件库）。运行在 `app.reevol.com` 这个域名的 iframe 里，受浏览器同源隔离，读不到我们店铺页面上的任何东西。
- 我们建单时交给收单方的只有：商户号、支付引用、金额、币种、姓名、邮箱、账单地址，以及一个由邮箱算出来的匿名买家编号（`Client::customer_id()`，HMAC，不是邮箱本身）。不发手机号、商品、IP（`Hub::payload()` 的白名单和 `Client::body()`）。
- 脚本里出现的外部主机：他们自己的接口和登录服务（`api.40seas.com`、`auth-v2.reevol.com` 等）、`js.stripe.com`、`fonts.googleapis.com`、Datadog、两个 CloudFront 静态主机、`www.zyla.com`（一种付款方式，本商户没有）、`wa.me`（链接）。
- **Datadog RUM + 会话回放是开着的，而且是 100%**：`sessionSampleRate:100`、`sessionReplaySampleRate:100`、`trackUserInteractions:true`，`defaultPrivacyLevel:"mask-user-input"`（输入框里打的字打码，页面上显示的文字照录）、`enablePrivacyForActionName:true`，上报前把页面地址和来源地址过一遍 `gE()`。卡表单在 Stripe 自己的跨域 iframe 里，回放录不到。
- **Mixpanel 在这一版里是空壳**：`vendor` 里带着库，但 `kfe()` 返回的是 `{track:()=>{},identify:e=>{},…}`，所有统计调用什么都不做。`hubspot` 只是数据模型里的字段名。没有 Google Analytics、Facebook 像素、TikTok、Hotjar、FullStory、LogRocket、Segment、Sentry、Intercom、Clarity、PostHog。
- 只能说明当天这一版：他们两天里从 0.0.602 发到了 0.0.605，随时会变；他们服务器拿到数据之后怎么用，从外面看不到。老通道（`valewood-llc.com`）的页面没有查过。

## 付款页版面改成「框固定占满屏幕」（2026-12-02 晚，0.2.7，还没发布）

店主发来一段 iPhone 录屏（李军店订单 12054，84 秒），说「iframe 设置为 top，看看能不能解决这个下拉的问题」。把录屏按帧拆开看到的：

- **75–77 秒，下拉刷新。** 顾客往回滚到页面最上面，再往下拉，Safari 的「下拉刷新」把整页重载，访客信息、卡表单全没了，回到第一步。这就是「下拉的问题」。
- **14 秒起，自动放大。** 点进访客表单的输入框，iOS 把整页放大（他们的输入框字号小于 16px），之后一直是放大的，右边一截被切掉。
- 42–66 秒：点开 Credit or Debit Card 后「Loading payment form…」转了二十多秒才出卡表单。这是收单方 / Stripe 那一侧的加载，不是我们的页面；录屏像是在国内网络下测的，美国顾客不一定这么慢，没法从我们这边证实。
- 66 秒：Stripe 卡表单里只有「银行卡」「银行」两个页签，没有 Apple Pay。和前面查到的一致：内嵌下钱包不出现。

改法（`includes/class-pay.php`，README「本站付款页」有说明）：

- 整页不再滚动。框固定在屏幕上，顶着店名条和三步提示占满剩下的地方，顾客只在框里滚；`html, body { overflow:hidden; overscroll-behavior:none }` 关掉下拉刷新。
- 只对 iOS 在 viewport 上加 `maximum-scale=1`，挡住点输入框时的自动放大（顾客自己双指放大不受影响）；另加 `interactive-widget=resizes-content`，安卓上键盘弹出时框会跟着缩。
- 三步提示压成一条；钱包入口改成这一条右边的黑色小按钮；点了之后的提示可以关掉；原来页面底部的说明收进店名条右边的「Trouble paying?」。
- 框和屏幕一样大之后，收单方页面里按「正中间」摆的东西（比如 3DS 验证弹层）不会再落到屏幕外面。

沙盒验过的（`77eaf91f`，Chromium 模拟 393×760 手机和 1280×800 电脑，框里放的是主站 $1 测试单在收单方的真实页面，只看不付）：页面本身滚不动、只有框里在滚；往上滚过头页面不动、不重载；求助面板、钱包按钮、提示条的关闭都正常；电脑宽度下收单方页面是它自己的两栏排法；钱包开关关掉时没有那颗按钮。脚本另在模拟环境里跑过：iPhone / iPad 加 `maximum-scale=1`，Mac 和安卓不加。

**这台机器验不了的，要店主的 iPhone 确认**：下拉刷新是不是真的被挡住（靠的是 iOS 16 起才有的 `overscroll-behavior`）；键盘弹出时输入框是不是都看得见；自动放大是不是没有了。万一新版面在真机上有问题，退路是总后台取消「收银台嵌在本站付款页里」（顾客直接跳收单方页面），或者回滚这一次发布。

过程里的一个插曲：共用的代码目录在 15:43 UTC 被另一个会话切到了 `claude/store-inbox`，这次的两个提交（`b5d3c639`、`77eaf91f`）因此落在那条分支上。没有动对方的分支和未提交文件；把本地 `codex/checkout-acceptance-20261105` 快进到 `77eaf91f`，之后在一份单独的 worktree 里提交和推送。

**发布前要知道**：`origin/codex/checkout-acceptance-20261105` 上还有一个别的会话做的、没上线的改动 `ee2c137d`（peptide-core 0.34.27：从付款通道按返回不再丢资料、点付款有没填的会滚过去）。发布工具发的是分支最新一次提交，所以这次发布会把它一起带上线。
