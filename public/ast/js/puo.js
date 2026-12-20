
layui.config({
	base : "ast/extends/"
}).use(['jquery', 'layer', 'navTree'],function(){
	var layer = layui.layer, 
		navTree = layui.navTree,
		$ = layui.jquery;	
		
	
	if(! new RegExp(/^http(s*):\/\//).test(window.location.href)){
		layer.alert("很抱歉您还没有部署！", {"title": "部署提示"});
	}
	
	
	
	
	
	$(".hideMenu").on("click", function(){
		$("body").toggleClass("layout-beta");
        window.sessionStorage.setItem("layout-beta", $("body").hasClass("layout-beta"));
	});

		
	$(".clearCache").on("click", function(){		
		var layerIndex = layer.msg('清除缓存中，请稍候…', {icon: 16, time:false, shade:0.8});
		var localData = window.localStorage, sessionData = window.sessionStorage;
		for(var i=0; i<localData.length; i++){
			var localKey = localData.key(i) || "";
			var notClearKeys = ["current_nav"].join(",");
			if(notClearKeys.indexOf(localKey) == -1){
				window.localStorage.removeItem(localKey);
			}
		}
		for(var j=0; j<sessionData.length; j++){
			var sessionKey = sessionData.key(j) || "";			
			var notClearSessionKeys = ["current_user", "current_user_name"].join(",");
			if(notClearSessionKeys.indexOf(sessionKey) == -1){				
				window.sessionStorage.removeItem(sessionKey);
			}
		}
        window.setTimeout(function(){
            layer.close(layerIndex);
            layer.msg("缓存清除成功！");
        }, 1000);
	});

	
	$(".logout").on("click", function(){
		var layerIndex = layer.msg('安全退出中，请稍候', {icon: 16, time: false});
		
        $.get("api/logout", function(res) {
			if(res){
				console.log("退出成功，将跳转至登录页");
			} else{
				console.log("退出系统失败，退出过程中发生异常");
			}
        }).fail(function () {
            console.log("退出系统失败，退出过程中发生异常");
        }).always(function () {            
			layer.close(layerIndex);
			window.goLogin();
        });
	});	
	
	
    $('.layout-mobile-aside').on('click', function(){
		$('body').addClass('layout-mobile-beta');
		return false;
	});
    $('.layout-mobile-shadow').on('click', function(){
		$('body').removeClass('layout-mobile-beta');
		return false;
	});
		

	var winResize = function() {
		var docWidth = $(window).width();
		if (docWidth > 767) {
			$("body").removeClass("layout-beta");
		} else {
			$("body").addClass("layout-beta");			
			
			
			$("body").on("click", "a.navHyperLink", function(){
				$('.layout-mobile-shadow').trigger("click");
			});			
		}
	};	
	
	winResize();
	
	
    $(window).on("resize", function () {        
        window.setTimeout(function () {
            winResize();
        }, 500);	
	});
	
	var dateNow = new Date();
	$(".thisYear").text(dateNow.getFullYear());
});
