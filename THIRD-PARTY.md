# 第三方组件与许可说明

LayLedger（莱账）本体以 MIT 许可证发布（见根目录 `LICENSE`）。以下为随包分发或运行所需的第三方组件：

## layui 2.13.9

- 位置：`static/layui/`（`layui.js`、`css/layui.css`、`font/iconfont.*`）
- 许可：MIT License
- 版权：Copyright (c) layui 团队（https://layui.dev）
- 声明保留方式：`static/layui/layui.js` 文件首行 `/** v2.13.9 | MIT Licensed */` 及各文件原有版权注释均未修改，随源码一并分发即满足 MIT 的保留声明义务。

## PHP / MySQL

- 代码全部基于 PHP 内置扩展（PDO、mbstring、json、openssl random_bytes）编写，**未引入任何 Composer 依赖或第三方 PHP 库**。
- 密码散列使用 PHP 原生 `password_hash(PASSWORD_DEFAULT)`，未使用外部加密库。
- 前端除 layui 外无其他第三方脚本，**无 CDN 外链**，`static/` 之外不加载任何远程资源。

## 界面风格说明

界面参考了 layuiAdmin 的经典后台布局思路（白色侧栏、彩色圆形图标、多标签页）。`static/theme.css` 与 `static/app.js` 为自研代码，未复制 layuiAdmin 的源码文件；layuiAdmin 为 layui 团队的商业产品，本项目与其无授权关系，也不包含其任何代码。
