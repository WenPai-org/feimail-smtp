=== FeiMail SMTP ===
Contributors: feimail, wenpai
Tags: smtp, email, wp_mail, mail log, multisite
Requires at least: 5.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

轻量级 WordPress SMTP 发信插件，提供常见邮箱快捷预设、发信测试、邮件日志审计与多站点网络统一配置。

== Description ==

FeiMail SMTP（菲邮 SMTP）帮助 WordPress 站点通过标准 SMTP 通道稳定发送事务邮件（如注册验证、找回密码、订单与评论通知），避免主机默认 `mail()` 函数被拒收或进入垃圾箱。

**核心功能：**

* **主流邮箱一键预设**：内置常见国内外企业邮与个人邮箱 SMTP 主机、端口与加密方式模板。
* **多站点网络治理**：支持在 WordPress 多站点网络后台统一配置 SMTP 通道，并可按策略选择锁定或允许子站覆盖。
* **常量覆盖支持**：支持在 `wp-config.php` 中通过 `FEIMAIL_SMTP_*` 常量安全声明发信凭据，不在数据库明文保存密码。
* **发信测试与日志查询**：内置测试发信工具、发送状态统计与可按天数自动清理的邮件发送日志。
* **WordPress Abilities 集成**：面向 WordPress 6.9+ 注册只读脱敏发信状态与日志摘要能力，确保密码、邮件正文与敏感凭据零泄露。
* **文派生态互联**：支持文派 L0 白标显示、站点环境诊断汇总与文派云桥安全更新通道。

== Installation ==

1. 在 WordPress 后台「插件 > 安装插件」上传插件压缩包，或将 `feimail-smtp` 目录上传至 `/wp-content/plugins/`。
2. 在「插件」页面启用 **FeiMail SMTP**。
3. 前往「工具 > FeiMail SMTP」填写发件人地址、SMTP 服务器、端口、加密方式与认证凭据。
4. 切换至「测试」标签页发送一封测试邮件，确认通道畅通。

== Frequently Asked Questions ==

= 为什么启用插件后发送测试邮件失败？ =

请先核对 SMTP 主机、端口与加密方式（SSL 通常为 465，TLS 通常为 587），并确认所填密码为邮箱服务商后台生成的「授权码 / 应用专用密码」而非网页登录密码。

= 如何在多站点网络中统一管理发信配置？ =

在多站点「网络管理 > 设置 > FeiMail SMTP」中启用网络配置后，可选择强制所有子站继承网络 SMTP 参数，或仅允许子站自定义发件人名称。

= 卸载插件时会删除我的 SMTP 设置和日志吗？ =

卸载脚本会按安全策略清理插件选项与计划任务；如通过 `wp-config.php` 常量配置凭据，则不会受数据库清理影响。

= 是否会向外部发送站点的 SMTP 密码或邮件内容？ =

不会。所有 SMTP 凭据仅用于与您指定的邮件服务器建立连接；站点诊断与服务状态接口均严格过滤密码、用户名及邮件正文。

== Changelog ==

= 1.1.1 =
* 新增文派 L0 生态钩子接入（`wenpai_plugin_display`、`wenpai_site_diagnostics`、`wpcy_service_status`），确保诊断与状态摘要零凭据泄露。
* 新增标准帮助与支持页（D-54）及文派联属插件推荐卡片（白标模式下自动隐藏）。
* 更新插件主页与更新元数据链接为 `https://feimail.com/`，补充 `readme.txt` 并声明支持至 WordPress 7.2。

= 1.1.0 =
* 接入文派双核运行库（`wenpai-admin-ui` + `wenpai-plugin-core`），使用 `UpdaterClient` 替代旧更新库。
* 新增多站点网络级 SMTP 配置策略与 WordPress 6.9+ 只读脱敏 Abilities 能力。
* 新增标准 `uninstall.php` 卸载清理脚本与离线测试套件。
