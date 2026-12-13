	$.tzsemform.typeList.push(
		{
			id:"fcurrencyds",
			name:"Currency DS",
			control_category:20
		}
	);
	$.tzsemform.controls[ 'fcurrencyds' ]=function(){  this.init();  };
	$.extend(
		$.tzsemform.controls[ 'fcurrencyds' ].prototype,
		$.tzsemform.controls[ 'fcurrency' ].prototype,
		{
			ftype:"fcurrencyds",
			init : function()
				{				
					$.extend(true, this, new $.tzsemform.controls[ 'datasource' ]() );
				},
			display:function()
				{
					return $.tzsemform.controls[ 'fcurrency' ].prototype.display.call(this);
				},
			editItemEvents:function()
				{
					$.tzsemform.controls[ 'fcurrency' ].prototype.editItemEvents.call(this);
					this.editItemEventsDS();
				},
			showAllSettings:function()
				{
					return $.tzsemform.controls[ 'fcurrency' ].prototype.showAllSettings.call(this)+this.showDataSource( [ 'database', 'posttype', 'taxonomy', 'user' ], 'single' );
				},
			showPredefined : function()
				{
					return '';
				}
		}
	);