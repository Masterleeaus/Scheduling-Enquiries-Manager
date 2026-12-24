/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, js/fields-admin/03_fbuilder.fcurrency.js. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */
		$.tzsemform.typeList.push(
			{
				id:"fcurrency",
				name:"Currency",
				control_category:3
			}
		);
        $.tzsemform.controls[ 'fcurrency' ] = function(){};
		$.extend(
			$.tzsemform.controls[ 'fcurrency' ].prototype,
			$.tzsemform.controls[ 'ffields' ].prototype,
			{
				title:"Currency",
				ftype:"fcurrency",
				predefined:"",
				predefinedClick:false,
				required:false,
				size:"small",
				readonly:false,
				currencySymbol:"$",
				currencyText:"USD",
				thousandSeparator:",",
				centSeparator:".",
				min:"",
				max:"",
				formatDynamically:false,
				display:function()
					{
						return '<div class="fields '+this.name+'" id="field'+this.form_identifier+'-'+this.index+'"><div class="arrow ui-icon ui-icon-play "></div><div title="Delete" class="remove ui-icon ui-icon-trash "></div><div title="Duplicate" class="copy ui-icon ui-icon-copy "></div><label>'+$.tzsemform.htmlEncode(this.title)+''+((this.required)?"*":"")+'</label><div class="dfield"><span class="uh">'+$.tzsemform.htmlEncode(this.userhelp)+'</span></div><div class="clearer"></div></div>';
					},
				editItemEvents:function()
					{
						//$.tzsemform.controls[ 'ffields' ].prototype.editItemEvents.call(this);
					}
		});