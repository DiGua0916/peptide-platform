# 沙盒快捷测试（结账 / 付款页）

目的：测的时候不用再一遍遍手打收货信息。只在沙盒 `sandbox-shop.vialcoveresearch.com` 上有效。

## 一、先登录一次，地址就永久带出来了

| 项 | 值 |
| --- | --- |
| 登录页 | <https://sandbox-shop.vialcoveresearch.com/my-account/> |
| 用户名 | `test.buyer` |
| 密码 | `75Gj7e9brrnU33ypILTQ` |

勾上「Remember me」，以后这台手机／电脑都不用再登。登录后结账页会自动带出：

```
Test Buyer
test.buyer@sandbox.invalid
350 Fifth Avenue, Suite 7510
New York, NY 10118, United States (US)
2125550123
```

2026-12-01 实测：结账页上姓名、邮箱、地址、城市、州、邮编、国家、电话**八项全部自动填好**，一个字不用打。

## 二、一条网址直接到结账页（购物车已装好）

用的是本站本来就有的「付款链接」功能（`Cart_Links`，店主 2026-11-10 要的那个）：
`/?pc_cart=规格ID x 数量,…&pc_coupon=优惠码`。打开会先清空原购物车，按链接装好，直奔结账页。

| 用途 | 网址 |
| --- | --- |
| 最省事（，刚过  起订） | <https://sandbox-shop.vialcoveresearch.com/?pc_cart=11425x3> |
| 稍大一点（） | <https://sandbox-shop.vialcoveresearch.com/?pc_cart=11425x4> |
| 带优惠码 | `https://sandbox-shop.vialcoveresearch.com/?pc_cart=11425x3&pc_coupon=VIPFIRST10` |

`11425` = Bacteriostatic Water 0.9% / 10ml\*10vials / $19，最便宜又能过起订额的规格。
换别的商品就把 `11425` 换成那个**规格 ID**（不是商品 ID，本站所有商品都是多规格的）。
** 起订**是店里的规则，低于这个数结账页会拦住，所以数量别少于 3。

## 三、直接打开内嵌付款页（不走结账）

只想看付款页本身，不用下单：

| 订单 | 场景 | 网址 |
| --- | --- | --- |
| 12213 | 待付款，收银台嵌在里面 | <https://sandbox-shop.vialcoveresearch.com/?vc-ultipay-pay=12213&key=wc_order_HxN4BNX6NMYZw> |
| 12215 | 没有收银台会话 → 跳回订单付款页 | `?vc-ultipay-pay=12215&key=wc_order_iq0oVQLwVn0kM` |
| 12216 | 已付款 → 跳收款成功页 | `?vc-ultipay-pay=12216&key=wc_order_5X2lkWLgmLxAw` |

12213 里的 iframe 是**真实的收单方收银台**，看可以，别真付。

## 四、现在还做不到的

- **沙盒的结账页上没有 GoodCard**，只有「Sandbox test — no charge」。因为沙盒域名解析到 127.0.0.1，店铺访问总后台被 `reject_unsafe_urls` 拦掉（`hub_unreachable`），拿不到收款策略，网关就不显示。所以「结账 → 下单 → 内嵌付款页」这一整条在沙盒里走不通，付款页只能按上面第三节直接开。
  一个 5 行的沙盒专用 mu-plugin（`http_request_host_is_external` 对总后台域名返回 true）就能打通，还没做。
- 收单方收银台上那一屏（First name / Last name / Email）**预填不了**，照第一节那组填。原因见 `docs/handoffs/ultipay-integration-2026-11-29.md`。

换密码：`sudo -u vcsandbox wp --path=/srv/vialcove-sandbox/shop/public user update test.buyer --user_pass=新密码`
