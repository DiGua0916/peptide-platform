# VialCove Ultipay 收款 0.1.1

Ultipay 托管收银台。和 `peptide-panapay` **完全分开**：自己的命名空间（`VialCove\Ultipay`）、自己的选项、自己的三张数据表、自己的 REST 命名空间（`vc-ultipay/v1`）、自己的总后台页面、自己的 WooCommerce 付款方式（`vc_ultipay`）。两个插件不互相调用，也不共用任何常量或选项；停掉一个不影响另一个。

唯一的共同依赖是平台级设施，不属于任何一套支付协议：

| 依赖 | 用途 |
| --- | --- |
| `\PeptideCore\Hq_Connector` | 店铺端拿总后台连接身份（uuid + 连接密钥） |
| `\PeptideHq\Sites` / `\PeptideHq\Site_Urls` | 总后台端的店铺名单和地址 |
| `\PeptideHq\Alerts` | 需要人看的异常开提醒（可选，没有就只落库） |

连接密钥两套协议都会用到，但签名串前缀不同（本插件是 `vc-ultipay-v1`），所以一套协议的签名不可能在另一套上通过。

## 一句话结构

总后台保存商户配置、建请款、收收单方回调、把结果签名回写给店铺；店铺保留自己的 WooCommerce 订单、库存和客户资料，拿不到任何商户参数。卡号在收单方的收银台输入，本站不提供收卡表单。

```
顾客结账 → 店铺 Gateway → (签名) 总后台 /hub/session → Ultipay /api/public/checkouts
                                                             ↓ redirect_url
                                              顾客去 link.reevol.com 付款
收单方 → 总后台 /hub/notify?t=<token> → events（outbox）→ (签名) 店铺 /store/event → payment_complete()
```

## 三个主机不是一个主机（2026-11-29 实测）

说明书 V2.0 的 cURL 示例把接口写在门户地址 `ckt.ultipay365.com` 上，那是错的：那个地址 POST 一律 405（nginx 把它当静态站点，GET 反而返回门户的 index.html）。真实接口是门户前端自己打的 `api-ckt.ultipay365.com/api`。

| 用途 | 主机 | 填在哪 |
| --- | --- | --- |
| 接口（建单、对账） | `api-ckt.ultipay365.com` | 「网关地址」填 `https://api-ckt.ultipay365.com` |
| 商户门户、补登记页 | `ckt.ultipay365.com` | — |
| 收银台（买家付款页） | `link.reevol.com` | **必须**加进「可信收银台域名」 |

网关主机还要加进总后台 `wp-config.php` 的 `WP_ACCESSIBLE_HOSTS`，否则 `WP_HTTP_BLOCK_EXTERNAL` 会在发请求前就拦下来（后台的往来记录里会显示「本地策略：已阻止该地址」）。

实测的正常返回：

```
{"order_id":8790,"status":"AWAITING_PAYMENT","need_registration":false,
 "redirect_url":"https://link.reevol.com/reevol/meiji/697340","message":"支付链接生成成功"}
```

- 重复商户订单号 → **400** `{"detail":"重复订单：该商户订单号已存在"}`（不是 409）。那种情况请款其实已经存在，所以 400 一律按 `unknown` 处理，不放掉订单占用。
- 入参校验失败 → **422** + `detail` 列表。只有这种才判定没建单（`failed`）。

## 配置（总后台 → Ultipay 收款）

| 字段 | 说明 |
| --- | --- |
| 买家看到的付款名称 / 付款说明 | 下发给授权店铺的展示文案，店铺改不了 |
| 网关地址 | `https://api-ckt.ultipay365.com`，只接受公网 HTTPS 源，不带路径 |
| 商户号 | `MCH-…` |
| 可信收银台域名 | 每行一个精确域名，不支持通配符；网关域名自动纳入。少了 `link.reevol.com` 会建单成功但付款会话判为未确认 |
| 平台公钥 | 单行 `ssh-ed25519` 或 PEM。**留空表示回调按明文 JSON 接收** |
| 支付回调地址 | 保存后生成，整条（含 `t=`）填进收单方后台 |
| 开启收款 / 测试商户 | 新建默认关闭 + 测试商户。正式环境不能开着测试商户收款 |
| 授权店铺 | 只跑主站就**不要**勾「全部已接入店铺」，单独勾 s0001 |

一个商户一条配置。配置里没有对称密钥，所以不做加密存储：商户号和网关本来就要发给收单方，平台公钥是公钥，回调 token 要在页面上显示给人复制。真正的资金凭据（卡号、对账用的 API_KEY）不在这里——T+1 对账接口本插件没有接，也不保存 API_KEY。

## 回调入口

地址是 `?rest_route=/vc-ultipay/v1/hub/notify&t=<32 位十六进制>`。token 是来源凭证：**还没开验签的阶段，它是唯一挡住伪造 SUCCESS 的东西**，不要外发、不要去掉参数。页面上可以勾选重新生成，旧地址立即失效，必须同步更新收单方后台。

收单方保存了商户公钥之后，回调报文变成 `{data, sign}`。验签用的是**原始报文里 data 成员的字节**，不是把解出来的数组重新编码——重新编码会改掉键序、空格和转义，一定验不过（文档也写明「紧凑 JSON 不等于自行按键排序」）。平台公钥在建单时就冻结在这笔付款自己的记录上，配置后来换公钥不影响在途付款；反过来，建单时还没有公钥的那一批，回调仍按未验签接收并记一条往来记录。验签失败一律拒收并开提醒，不降级成不验签。

| event | 处理 |
| --- | --- |
| `charge.buyer.succeeded` | 进 outbox，回写店铺并 `payment_complete()` |
| `payout.ready` | 只记录。资金就绪是阶段变化，不再记一次收款 |
| `charge.buyer.refunded` / `charge.buyer.partially-refunded` | 记一条 review 事件并开提醒，**不自动改订单**。回调不带本次退款金额，按「订单号＋状态」去重会漏掉后续退款 |

回调带了金额币种就和这笔付款冻结的比对，不一致直接拒收并开提醒；商户号对不上也拒收。金额币种永远以我们自己的订单为准。

## 两道财务闸

- **总后台**：`attempts.active_order` 唯一索引保证同一订单同时只有一次在建/已建的付款；`events.unique_order` 和 `unique_tx` 唯一索引保证同一订单只有一条成功事件、同一上游交易号只记一次。回调重放、payout.ready、退款都不会再记一次收款；抢不到唯一索引的落 review，留证据但绝不回写第二次收款。
- **店铺**：回写时用 `wp_options` 的一次唯一插入抢这个订单的收款权（HPOS 和 CPT 都适用，WooCommerce 的 meta 没有唯一约束）。赢的那次才 `payment_complete()`；同一个事件重投直接回 `paid`（投递重试是正常的）；换一个事件来抢同一个订单记为 `review` 并在订单上留备注。金额币种和订单不符、或支付引用已经不是订单当前那一条，也记 `review` 不记账。

创建结果为 `unknown`（超时、5xx、解析不出来）时**不放掉订单占用**，因为请款可能已经建好了；只有明确的 422 才算 `failed`。店铺侧这时提示顾客不要重复下单、稍后在订单页继续或联系店铺。

## 这套协议本身的限制（不是实现偷懒）

1. **没有查单接口。** 文档只有建单、回调、T+1 对账。回调丢了只能等第二天对账或人工进门户看，程序查不了。所以回调入口必须一直可达。
2. **没有返回地址。** 请款接口里没有 return_url 这个字段。顾客付完留在 `link.reevol.com`，不会跳回店铺；订单只认回调。店铺侧待付款页照常工作，但顾客看不到本站的收款成功页。
3. **需要补登记又没返回地址时只能待核对。** 补登记页在门户主机上，不在接口主机上，代码不会凭空拼地址。正常传齐姓名、邮箱和地址时 `need_registration` 是 false。
4. **只有生产环境，没有沙盒。** 建单（生成请款链接）本身不扣钱，可以安全联调；验证付款必须一笔真实小额订单。本项目的服务器沙盒也帮不上建单这一段：`mu-plugins/000-server-sandbox-guard.php` 故意拦掉所有对外 HTTP，沙盒里只能验回调入口。
5. **不做退款。** `supports` 只有 `products`。退款走收单方门户，人工核对后在店铺里处理。

## 安装

两端都放 `wp-content/plugins/peptide-ultipay` 并启用。总后台需要 `peptide-hq`（不需要 WooCommerce），店铺需要 WooCommerce 和 `peptide-core`（提供总后台连接身份）。首次启用会建三张表；表建不出来、或唯一索引建不出来，就不会写版本标记，插件也不会收款。

生产必须有系统级每分钟的 WordPress 定时任务：结果回写靠 `vc_ultipay_relay`，不能指望有人打开页面触发 WP Cron。

## 本轮实际验收

- `tests/signature-pure.php` 32 项通过：OpenSSH 单行和 PEM 公钥解析、截断与多余尾巴的 blob 一律拒掉、base64 / base64url / 十六进制签名解码、改一个字节就验不过、换一把公钥验不过、data 原始子串在 sign 在前、带空格、嵌套同名键、字符串里出现 `"data":` 等情况下都能正确切出，并验证「重新编码后验不过」。
- `tests/client-response-pure.php` 53 项通过：端点、请求头、不跟跳转、只发一次；请求体字段按文档且**不含** return_url / notify_url / sign；缺字段的七种返回一律 unknown 且不泄露地址；400 重复订单按 unknown、422 才算 failed；本地策略和非法网关在发请求前就拦住；顾客编号稳定、跨店不同、不含邮箱。
- 30 个 PHP 文件 `php -l` 通过，`assets/checkout.js` `node --check` 通过。
- 真实建单实测通过（2026-11-29，$1.00，未支付），返回 `order_id 8790` 和 `link.reevol.com` 的收银台链接。

**没有验收的**：店铺端完整下单流程、真实付款、真实回调的实际字段名和签名编码、正式结算、T+1 对账。真实回调的字段名若和文档第 8 节不一致，需要按实际报文再对一次——验签用原始 data 字节，对键序和空格不敏感，但字段名不一样就取不到值。
