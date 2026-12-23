	// Customer photos (issue #581). The server checks every file again: type by content, size and count.
	$.tzsemform.controls[ 'ffile' ]=function(){};
	$.extend(
		$.tzsemform.controls[ 'ffile' ].prototype,
		$.tzsemform.controls[ 'ffields' ].prototype,
		{
			title:"Photos",
			ftype:"ffile",
			required:false,
			size:"medium",
			multiple:true,
			maxFiles:5,
			maxBytes:5242880,
			show:function()
				{
					var several = ( this.multiple === true || this.multiple === 1 || this.multiple === "true" || this.multiple === "1" ),
						limit = several ? this.maxFiles : 1,
						hint = several ? "JPEG, PNG or WebP, up to " + limit + " photos, 5 MB each" : "JPEG, PNG or WebP, up to 5 MB",
						help = ( this.userhelp ? $.tzsemform.htmlEncode( this.userhelp ) + " " : "" ) + hint;
					return '<div class="fields '+$.tzsemform.htmlEncode(this.csslayout)+'" id="field'+this.form_identifier+'-'+this.index+'"><label for="'+$.tzsemform.htmlEncode(this.name)+'">'+$.tzsemform.htmlEncode(this.title)+((this.required)?"<span class='r'>*</span>":"")+'</label><div class="dfield"><input id="'+$.tzsemform.htmlEncode(this.name)+'" name="'+$.tzsemform.htmlEncode(this.name)+'[]" type="file" accept="image/jpeg,image/png,image/webp" data-tzsem-max-files="'+limit+'" data-tzsem-max-bytes="'+this.maxBytes+'" aria-describedby="'+$.tzsemform.htmlEncode(this.name)+'_hint" class="field '+$.tzsemform.htmlEncode(this.size)+((this.required)?" required":"")+'"'+(several?' multiple="multiple"':'')+' /><span class="uh" id="'+$.tzsemform.htmlEncode(this.name)+'_hint">'+help+'</span></div><div class="clearer"></div></div>';
				},
			after_show:function()
				{
					// Tell the customer at once when a photo is too large or there are too many, before the form is sent.
					var input = $( "[id='" + this.name + "']" );
					input.on( "change", function()
						{
							var max = parseInt( this.getAttribute( "data-tzsem-max-files" ), 10 ) || 1,
								bytes = parseInt( this.getAttribute( "data-tzsem-max-bytes" ), 10 ) || 0,
								message = "";
							if ( this.files && this.files.length > max ) {
								message = max > 1 ? "Please choose up to " + max + " photos." : "Please choose one photo.";
							} else if ( this.files && bytes ) {
								for ( var i = 0; i < this.files.length; i++ ) {
									if ( this.files[ i ].size > bytes ) { message = "Each photo can be up to 5 MB."; break; }
								}
							}
							// The choice is cleared, so nothing too large is sent; the customer picks again.
							if ( message ) { this.value = ""; window.alert( message ); }
						} );
				},
			val:function()
				{
					return 0;
				}
		}
	);
