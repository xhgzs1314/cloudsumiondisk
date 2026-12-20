#### ///
#### 更新日志(v1.68)
1. 优化上传文件时Redis连接复用
2. 美化<分享空间>页UI,并适配手机端
3. 加入<分享空间>用户配置资源自检机制,避免出现访问时报错"配置文件错误"问题
4. 美化首页UI
5. 优化<人机验证>逻辑
6. 美化<安装首页>UI
#### 介绍
CloudsumionDisk网盘，支持两端互通，可后台灵活调整用户存储容量与下载流量，同时支持个性化定制分享空间，包括访问码、背景图和标题栏。其下载功能支持限速设置，且可在后台修改。此外，网盘配备VIP机制，用户可通过CDK兑换VIP，享受不限速及大容量存储特权。网盘同时支持雨云OSS，个人分享空间可支持文件夹管理，满足用户多样化需求

#### 安装教程
1.  你需要有一台云服务器，配置至少2h2g，系统推荐Debian、centos、运行环境推荐Apache
2.  下载本项目（压缩包），并将其上传到你的站点根目录，解压，删除压缩包
3.  安装Redis扩展，IMAP扩展（可选）；Redis一定要设置Password
4.  解除proc_open函数禁用
5.  绑定域名
6.  访问站点，跳转到install，开始安装
7.  根据指引，完成安装
8.  访问后台（后台地址默认是admin）
9.  登录
10. 根据引导操作，完成！
#### 使用说明
1. PHP版本大于等于8.02
2. Mysqil version >= 5.7(utf8mb4)
3. 如果是Nginx，配置伪静态


```
if ($uri ~ "^/admin/"){
    set $rule_0 1;
}
if ($uri ~ "^/share/"){
    set $rule_0 1;
}
if ($uri ~ "^/uploads/"){
    set $rule_0 1;
}
if (!-f $request_filename){
    set $rule_0 1;
}
if (!-d $request_filename){
    set $rule_0 1;
}
if ($rule_0 = "1"){
    rewrite ^/ /files/requestadmin.php last;
}
```

---------------------------------------
Apache

```
ErrorDocument 404 /404.php
RewriteEngine On
RewriteCond %{REQUEST_URI} ^/admin/ [OR]
RewriteCond %{REQUEST_URI} ^/share/ [OR]
RewriteCond %{REQUEST_URI} ^/uploads/ [OR]
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ /files/requestadmin.php [L]
```


