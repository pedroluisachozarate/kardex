package com.nativephp.mobile.network

import android.app.*
import android.content.*
import android.graphics.*
import android.graphics.pdf.PdfRenderer
import android.os.*
import android.print.*
import android.provider.MediaStore
import android.view.*
import android.widget.*
import androidx.core.content.FileProvider
import org.json.JSONObject
import java.io.*
import java.util.concurrent.Executors
import kotlin.math.*

class KardexPdfViewer(private val host: androidx.activity.ComponentActivity, private val file: File, private val meta: JSONObject) :
    Dialog(host, android.R.style.Theme_Material_Light_NoActionBar) {
    private val green = Color.rgb(4,120,95)
    private val ink = Color.rgb(24,43,63)
    private val missing = meta.optInt("missing")
    private val renderer = PdfRenderer(ParcelFileDescriptor.open(file, ParcelFileDescriptor.MODE_READ_ONLY))
    private val count = renderer.pageCount
    private val queue = Executors.newSingleThreadExecutor()
    private fun dp(v:Int) = (v * context.resources.displayMetrics.density).roundToInt()
    private fun label(value:String, size:Int = 14) = TextView(context).apply {
        text = value
        textSize = size.toFloat()
        setTextColor(ink)
        gravity = Gravity.CENTER
    }
    private val indicator = label("")
    private fun bar() = LinearLayout(context).apply {
        gravity = Gravity.CENTER
        setPadding(dp(5),dp(4),dp(5),dp(4))
        setBackgroundColor(Color.WHITE)
    }
    private fun LinearLayout.action(title:String, description:String = title, primary:Boolean = false, block:()->Unit) {
        val button = Button(context).apply {
            text = title
            contentDescription = description
            isAllCaps = false
            textSize = if (title.length < 3) 20f else 13f
            setPadding(0,0,0,0)
            minWidth = 0
            setTextColor(if(primary) Color.WHITE else green)
            backgroundTintList = android.content.res.ColorStateList.valueOf(if(primary) green else Color.rgb(238,247,245))
            setOnClickListener { block() }
        }
        addView(button,LinearLayout.LayoutParams(0,dp(52),1f))
    }
    private val headerBar = bar()
    private val footerBar = bar()
    private val paper = Pages()
    override fun onCreate(state:Bundle?) {
        super.onCreate(state)
        val layout = LinearLayout(context).apply { orientation = LinearLayout.VERTICAL }
        headerBar.action("←","Volver") { dismiss() }
        headerBar.addView(label(meta.optString("title") + "\n" + meta.optString("type") + " · " + meta.optString("status"),14),
            LinearLayout.LayoutParams(0,-2,4f))
        layout.addView(headerBar)
        layout.addView(label(if(missing>0) "Fotos faltantes: $missing · PDF incompleto" else "Última versión guardada",12).apply {
            setBackgroundColor(if(missing>0) 0xffffedce.toInt() else 0xffe6f5ef.toInt())
            setPadding(0,dp(6),0,dp(6))
        })
        layout.addView(paper,LinearLayout.LayoutParams(-1,0,1f))
        layout.addView(bar().apply {
            action("‹","Página anterior") { paper.move(-1) }
            addView(indicator,LinearLayout.LayoutParams(0,-2,2f))
            action("›","Página siguiente") { paper.move(1) }
            action("−","Reducir") { paper.zoom(0.75f) }
            action("+","Ampliar") { paper.zoom(1.33f) }
        })
        footerBar.action("Compartir",primary=true) { export { share() } }
        footerBar.action("Descargar") { export { save() } }
        footerBar.action("Imprimir") { export { printFile() } }
        layout.addView(footerBar)
        window?.setDecorFitsSystemWindows(false)
        layout.setBackgroundColor(Color.WHITE)
        layout.setOnApplyWindowInsetsListener { view, insets ->
            val safe = insets.getInsets(WindowInsets.Type.systemBars() or WindowInsets.Type.displayCutout())
            view.setPadding(safe.left,safe.top,safe.right,safe.bottom)
            insets
        }
        setContentView(layout)
        layout.requestApplyInsets()
        setOnDismissListener {
            queue.execute { renderer.close() }
            queue.shutdown()
        }
    }

    private fun notice(msg:String) = host.runOnUiThread { Toast.makeText(host,msg,Toast.LENGTH_LONG).show() }
    private fun export(action:()->Unit) {
        val run = { runCatching(action).onFailure { notice("No se pudo completar la acción.") } }
        if(missing == 0) run() else AlertDialog.Builder(context)
            .setTitle("PDF incompleto").setMessage("Faltan fotos ($missing). ¿Continuar de todos modos?")
            .setNegativeButton("Cancelar",null).setPositiveButton("Continuar") { _,_ -> run() }.show()
    }
    private fun share() {
        val uri = FileProvider.getUriForFile(host,host.packageName+".fileprovider",file)
        host.startActivity(Intent.createChooser(Intent(Intent.ACTION_SEND).apply {
            type = "application/pdf"
            putExtra(Intent.EXTRA_STREAM,uri)
            addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
        },"Compartir PDF"))
    }
    private fun downloaded(uri:android.net.Uri, name:String) {
        val manager = host.getSystemService(NotificationManager::class.java)
        val channel = "kardex_downloads"
        val fallback = "Guardado en Descargas/Kardex/$name"
        fun notifyUser() {
            runCatching {
                manager.createNotificationChannel(NotificationChannel(channel,"Descargas de Kardex",NotificationManager.IMPORTANCE_DEFAULT))
                check(manager.areNotificationsEnabled() && manager.getNotificationChannel(channel).importance > 0)
                val open = Intent(Intent.ACTION_VIEW).setDataAndType(uri,"application/pdf")
                    .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
                val tap = PendingIntent.getActivity(host,0,open,PendingIntent.FLAG_IMMUTABLE)
                manager.notify(uri.toString(),1,Notification.Builder(host,channel)
                    .setSmallIcon(android.R.drawable.stat_sys_download_done)
                    .setContentTitle("PDF guardado en Descargas/Kardex")
                    .setContentText(name).setContentIntent(tap).setAutoCancel(true).build())
            }.onFailure { notice(fallback) }
        }
        if (Build.VERSION.SDK_INT < 33 || host.checkSelfPermission(android.Manifest.permission.POST_NOTIFICATIONS) == 0) {
            notifyUser()
        } else if (!host.isDestroyed && !host.isFinishing) {
            lateinit var launcher: androidx.activity.result.ActivityResultLauncher<String>
            launcher = host.activityResultRegistry.register("pdf-$uri",androidx.activity.result.contract.ActivityResultContracts.RequestPermission()) { granted ->
                launcher.unregister()
                if(granted) notifyUser() else notice(fallback)
            }
            launcher.launch(android.Manifest.permission.POST_NOTIFICATIONS)
        }
    }
    private fun save() {
        footerBar.getChildAt(1).isEnabled = false
        Thread {
            val resolver = host.contentResolver
            val values = ContentValues().apply {
                put(MediaStore.MediaColumns.DISPLAY_NAME,file.name)
                put(MediaStore.MediaColumns.MIME_TYPE,"application/pdf")
                put(MediaStore.MediaColumns.RELATIVE_PATH,Environment.DIRECTORY_DOWNLOADS+"/Kardex/")
                put(MediaStore.MediaColumns.IS_PENDING,1)
            }
            runCatching {
                val uri = checkNotNull(resolver.insert(MediaStore.Downloads.getContentUri(MediaStore.VOLUME_EXTERNAL_PRIMARY),values))
                try {
                    checkNotNull(resolver.openOutputStream(uri)).use { out -> file.inputStream().use { it.copyTo(out) } }
                    values.clear()
                    values.put(MediaStore.MediaColumns.IS_PENDING,0)
                    check(resolver.update(uri,values,null,null)>0)
                    val name = checkNotNull(resolver.query(uri,arrayOf(MediaStore.MediaColumns.DISPLAY_NAME,MediaStore.MediaColumns.SIZE),null,null,null)).use {
                        check(it.moveToFirst() && it.getLong(1) == file.length() && it.getLong(1)>0)
                        it.getString(0)
                    }
                    host.runOnUiThread { downloaded(uri,name) }
                } catch(e:Exception) {
                    resolver.delete(uri,null,null)
                    throw e
                }
            }.onFailure { notice("No se pudo guardar el PDF.") }
            host.runOnUiThread { footerBar.getChildAt(1).isEnabled = true }
        }.start()
    }
    private fun printFile() {
        host.getSystemService(PrintManager::class.java).print(file.name,object:PrintDocumentAdapter(){
            override fun onLayout(old:PrintAttributes?, attrs:PrintAttributes, signal:CancellationSignal, cb:LayoutResultCallback, extras:Bundle?) {
                if(signal.isCanceled) cb.onLayoutCancelled()
                else cb.onLayoutFinished(PrintDocumentInfo.Builder(file.name).setPageCount(count)
                    .setContentType(PrintDocumentInfo.CONTENT_TYPE_DOCUMENT).build(),false)
            }
            override fun onWrite(pages:Array<out PageRange>, dest:ParcelFileDescriptor, signal:CancellationSignal, cb:WriteResultCallback) {
                Thread {
                    try {
                        FileOutputStream(dest.fileDescriptor).use { out -> file.inputStream().use { it.copyTo(out) } }
                        if(signal.isCanceled) cb.onWriteCancelled() else cb.onWriteFinished(arrayOf(PageRange.ALL_PAGES))
                    } catch(e:Exception) { cb.onWriteFailed("No se pudo imprimir.") }
                }.start()
            }
        },null)
    }

    // Todas las hojas de Kardex son carta. Solo se rasterizan las visibles.
    private inner class Pages:View(host) {
        private val images = mutableMapOf<Int,Bitmap>()
        private val loading = mutableSetOf<Int>()
        @Volatile private var wanted = IntRange.EMPTY
        private val paint = Paint(Paint.FILTER_BITMAP_FLAG)
        private var scale = 1f
        private var leftPx = 0f
        private var topPx = 0f
        private val gap = dp(10)
        private val pageWidth get() = max(1,width-gap*2)*scale
        private val stride get() = pageWidth*792/612+gap
        private val current get() = ((topPx+min(height/2f,stride/2))/stride).toInt().coerceIn(0,count-1)
        fun move(delta:Int) { topPx = (current+delta).coerceIn(0,count-1)*stride; invalidate() }
        fun zoom(factor:Float,px:Float=width/2f,py:Float=height/2f) {
            val old = scale
            val step = stride
            scale = (scale*factor).coerceIn(1f,4f)
            leftPx = (leftPx+px)*scale/old-px
            topPx = (topPx+py)*stride/step-py
            invalidate()
        }
        private val pinch = ScaleGestureDetector(host,object:ScaleGestureDetector.SimpleOnScaleGestureListener(){
            override fun onScale(d:ScaleGestureDetector):Boolean { zoom(d.scaleFactor,d.focusX,d.focusY); return true }
        })
        private val gestures = GestureDetector(host,object:GestureDetector.SimpleOnGestureListener(){
            override fun onDown(e:MotionEvent) = true
            override fun onScroll(a:MotionEvent?, b:MotionEvent, dx:Float, dy:Float):Boolean {
                if(!pinch.isInProgress){ leftPx+=dx; topPx+=dy; invalidate() }
                return true
            }
            override fun onDoubleTap(e:MotionEvent):Boolean { zoom(if(scale>1f) 1/scale else 2f,e.x,e.y); return true }
        })
        override fun onTouchEvent(e:MotionEvent):Boolean {
            pinch.onTouchEvent(e)
            gestures.onTouchEvent(e)
            return true
        }
        override fun onDraw(canvas:Canvas) {
            canvas.drawColor(0xffe5ebeF.toInt())
            leftPx = leftPx.coerceIn(0f,max(0f,pageWidth+2*gap-width))
            topPx = topPx.coerceIn(0f,max(0f,stride*count+gap-height))
            val visible = (topPx/stride).toInt()..min(count-1,((topPx+height)/stride).toInt())
            wanted = visible
            images.keys.retainAll(visible.toSet())
            val info = "${current+1} / $count · ${(scale*100).roundToInt()}%"
            if(indicator.text != info) indicator.text = info
            for(i in visible) {
                val x = gap-leftPx
                val y = gap+i*stride-topPx
                val rect = RectF(x,y,x+pageWidth,y+stride-gap)
                paint.color = Color.WHITE
                canvas.drawRect(rect,paint)
                val img = images[i]
                if(img!=null) canvas.drawBitmap(img,null,rect,paint)
                else if(!queue.isShutdown && loading.add(i)) {
                    val w = (width*2).coerceIn(800,1600)
                    queue.execute {
                        try {
                            if (i !in wanted || queue.isShutdown) {
                                post { loading.remove(i); invalidate() }
                                return@execute
                            }
                            val bitmap = Bitmap.createBitmap(w,w*792/612,Bitmap.Config.ARGB_8888)
                            bitmap.eraseColor(Color.WHITE)
                            renderer.openPage(i).use { it.render(bitmap,null,null,PdfRenderer.Page.RENDER_MODE_FOR_DISPLAY) }
                            post { loading.remove(i); images[i]=bitmap; invalidate() }
                        } catch(e:Exception) { post { notice("No se pudo mostrar la página."); dismiss() } }
                    }
                }
            }
        }
    }
}
