# 沙盒快捷测试（结账 / 付款页）

> **沙盒只能验页面，验不了收款。** 沙盒下单会直接成功（付款方式只有「Sandbox test — no charge」），
> 那是沙盒故意的，不代表支付通道通了。要验真实付款看最后一节。

目的：看结账页、付款页长什么样的时候，不用再一遍遍手打收货信息。只在沙盒 `sandbox-shop.vialcoveresearch.com` 上有效。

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

## 四、为什么沙盒验不了真实付款

不是漏配，是三道墙，前两道还是沙盒自己故意设的（`mu-plugins/000-server-sandbox-guard.php`）：

1. 沙盒把付款方式**裁到只剩**「Sandbox test — no charge」，GoodCard 就算可用也会被拿掉。
2. 沙盒**拦掉所有对外请求**（只放行沙盒自己的三个域名），总后台打不到收单方，建不了请款。
3. 收单方**只有生产环境**，回调地址在他们后台按商户登记、只有一个，指向生产总后台。沙盒永远收不到「已付款」。

（2026-12-01 早些时候这里写过「加 5 行沙盒插件就能打通」，那是错的：它只解决店铺访问总后台，过不了上面三道墙。）

## 五、真实付款怎么验（只能在生产主站）

0.2.2 起「本站付款页」的开关**默认开**（店主 12-02 定的）：发到生产约 1 分钟后，主站选 GoodCard 的顾客就走本站付款页。
内嵌页还没收过真钱，所以发完马上验：

1. 0.2.2 发到生产。
2. 在主站建一笔 $1 的内部测试单并生成真实收银台会话，得到一条
   `https://www.vialcovepeptides.com/?vc-ultipay-pay=<订单号>&key=<订单密钥>`。
3. 用手机打开它，在本站付款页里用真卡付 $1。看三件事：地址栏一直是本站；订单上出现「顾客已经打开收银台」；
   付完几秒内自己跳到本站收款成功页。
4. 哪一步不对：到总后台取消「收银台嵌在本站付款页里（不跳站）」并保存，60 秒内退回直接跳转。

测试单是后台建的访客单：建好 10 分钟之后才付完的话，WooCommerce 会在收款成功页前先让输一次订单邮箱
（它对访客订单的保护；真实顾客是在同一个浏览器里下的单，不会遇到）。

换密码：`sudo -u vcsandbox wp --path=/srv/vialcove-sandbox/shop/public user update test.buyer --user_pass=新密码`
