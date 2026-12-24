/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, js/fields-admin/33_fbuilder.fnumber.ds.js. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */
	$.tzsemform.typeList.push(
		{
			id:"fnumberds",
			name:"Number DS",
			control_category:20
		}
	);
	$.tzsemform.controls[ 'fnumberds' ]=function(){  this.init();  };
	$.extend(
		$.tzsemform.controls[ 'fnumberds' ].prototype,
		$.tzsemform.controls[ 'fnumber' ].prototype,
		{
			ftype:"fnumberds",
			init : function()
				{				
					$.extend(true, this, new $.tzsemform.controls[ 'datasource' ]() );
				},
			display:function()
				{
					return $.tzsemform.controls[ 'fnumber' ].prototype.display.call(this);
				},
			editItemEvents:function()
				{
					$.tzsemform.controls[ 'fnumber' ].prototype.editItemEvents.call(this);
					this.editItemEventsDS();
				},
			showAllSettings:function()
				{
					return $.tzsemform.controls[ 'fnumber' ].prototype.showAllSettings.call(this)+this.showDataSource( [ 'database', 'posttype', 'taxonomy', 'user' ], 'single' );
				},
			showPredefined : function()
				{
					return '';
				}
		}
	);