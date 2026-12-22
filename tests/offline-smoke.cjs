// Run with Node.js, Playwright and PHP. Uses two temporary SQLite databases on loopback.
const {chromium} = require('playwright');
const fs = require('node:fs'), path = require('node:path'), {spawn,spawnSync} = require('node:child_process');
const assert = require('node:assert/strict');
const root=path.resolve(__dirname,'..'), base=path.join(root,'tmp','device-qa-'+Date.now());
const port=19000+Math.floor(Math.random()*500), server='http://127.0.0.1:'+port, device='http://127.0.0.1:'+(port+1);
const php=process.env.PHP_BINARY || 'php', processes=[];
const urlOf = side => side === 'device' ? device : server;
const deviceRoot=path.resolve(process.env.KARDEX_TEST_DEVICE_ROOT || root);
// NativePHP supplies this key at startup. Simulate it with ephemeral, separate test keys.
const testKey=()=> 'base64:'+require('node:crypto').randomBytes(32).toString('base64');
const keys={device:testKey(),server:testKey()};
function env(side) {
    const local=side==='device', storage=path.join(base,side,'storage');
    // Use Livewire's real upload disk in our isolated storage, not its PHPUnit-only fake disk.
    return {...process.env, APP_ENV:'local', APP_KEY:keys[side], APP_DEBUG:'false', APP_URL:urlOf(side), DB_CONNECTION:'sqlite', DB_URL:'',
        DB_DATABASE:path.join(base,side,'test.sqlite'), SESSION_DRIVER:'file', SESSION_COOKIE:'qa_'+side, CACHE_STORE:'file',
        VIEW_COMPILED_PATH:path.join(storage,'framework','views'), LARAVEL_STORAGE_PATH:storage,
        KARDEX_DESKTOP_RUNTIME:String(local), KARDEX_MOBILE_ENABLED:String(local), KARDEX_MOBILE_LOCAL_HTTP:'true',
        KARDEX_SERVER_URL:server, KARDEX_DESKTOP_ORIGIN:device};
}
function run(side, args){
    const result=spawnSync(php,['-d','variables_order=EGPCS',...args],{cwd:root,env:env(side),encoding:'utf8',windowsHide:true});
    if(result.status!==0) throw Error(result.stderr+result.stdout);
    return result.stdout;
}
function prepare(side){
    const e=env(side);
    for (const dir of ['app/private','framework/views','framework/sessions','framework/cache/data','framework/php-uploads','logs']) fs.mkdirSync(path.join(e.LARAVEL_STORAGE_PATH,dir),{recursive:true});
    fs.writeFileSync(e.DB_DATABASE,'');
    run(side,['artisan','migrate','--force']);
}
const laravel=String.raw`require 'vendor/autoload.php'; $app=require 'bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); `;
async function start(side) {
    const appRoot=side==='device' ? deviceRoot : root;
    const uploadTmp=path.join(env(side).LARAVEL_STORAGE_PATH,'framework','php-uploads');
    const proc=spawn(php,[...(side==='device'?['-d','disable_functions=imagejpeg,imagewebp,imagecreatefromwebp']:[]),'-d','variables_order=EGPCS','-d','upload_tmp_dir='+uploadTmp,'-S',new URL(urlOf(side)).host,path.join(appRoot,'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')],{cwd:path.join(appRoot,'public'),env:env(side),stdio:'ignore',windowsHide:true});
    processes.push(proc);
    for(let n=0;n<40;n++) {
        try { const r=await fetch(urlOf(side)+'/up'); if(r.ok)return proc; } catch {}
        await new Promise(res=>setTimeout(res,250));
    }
    throw Error('No se pudo iniciar '+side);
}
(async()=>{
    let browser, page;
    const errors=[];
    try {
        prepare('server');prepare('device');
        run('server',['-r',laravel+String.raw`
            $u=App\Models\User::create(['name'=>'Prueba','email'=>'demo@example.test','password'=>'PruebaDemo123','role'=>'tecnico','active'=>true,'must_change_password'=>false]);
            $p=App\Models\Project::create(['name'=>'Proyecto local','client_id'=>App\Models\Client::create(['name'=>'Cliente'])->id,'description'=>'S']);
            $p->users()->attach($u);$p->templates()->create(['name'=>'Motor','fields'=>[],'preventive'=>['Inspección'],'corrective'=>[]]);`]);
        let central=await start('server');
        await start('device');
        browser=await chromium.launch({headless:true,channel:process.env.BROWSER_CHANNEL || 'msedge'});
        page=await browser.newPage({viewport:{width:390,height:844}});
        page.setDefaultTimeout(45000);
        page.on('pageerror',e=>errors.push(e.message));
        page.on('response',async r=>{
            if(r.url()===device+'/device/sync' && process.env.QA_VERBOSE) console.log('sync',await r.text().catch(()=>r.status()));
        });
        page.on('response',r=>{if(r.status()>=400)errors.push(r.status()+' '+new URL(r.url()).pathname);});
        await page.goto(device+'/mobile');
        await page.getByLabel('Correo electrónico').fill('demo@example.test');
        await page.getByLabel('Contraseña',{exact:true}).fill('PruebaDemo123');
        await page.getByRole('button',{name:'Ingresar'}).click();
        await page.waitForURL(device+'/');
        await page.goto(device+'/proyectos/1', {waitUntil:'domcontentloaded'});
        await page.getByRole('button',{name:'Agregar equipo'}).click();
        await page.locator('textarea').first().fill('Sin perder la pantalla');
        await page.locator('.footer-cancel').click();
        await page.locator('[data-keep-editing]').click();
        assert.equal(await page.locator('textarea').first().inputValue(),'Sin perder la pantalla');
        assert.ok(fs.existsSync(path.join(base,'device','storage','app','private','profiles','1.sqlite')));
        await new Promise(resolve=>{ central.once('exit',resolve); central.kill(); });
        await page.evaluate(()=>window.kardexSync());
        await page.locator('#device-status').filter({hasText:'Sin conexión'}).waitFor();
        assert.equal(await page.locator('textarea').first().inputValue(),'Sin perder la pantalla');
        await page.locator('button[type=submit].button').filter({hasText:'Guardar'}).click();
        await page.locator('.equipment-record-link').filter({hasText:'Provisional'}).waitFor();
        await page.reload();
        await page.locator('.equipment-record-link').filter({hasText:'Provisional'}).waitFor();
        await page.locator('.equipment-record-link').first().click();
        await page.locator('textarea').first().waitFor();
        assert.equal(await page.locator('textarea').first().inputValue(),'Sin perder la pantalla');
        await page.locator('textarea').first().fill('Descartar esta edición');
        await page.locator('.footer-pdf').click();
        await page.locator('#pdf-viewer canvas[data-ready]').first().waitFor({timeout:15000});
        await page.keyboard.press('Escape');
        await page.locator('#pdf-viewer').waitFor({state:'hidden'});
        assert.equal(await page.locator('textarea').first().inputValue(),'Descartar esta edición');
        await page.locator('.close-drawer').click();
        await page.locator('[data-confirm-discard]').click();
        await page.locator('[data-recovery-form]').waitFor({state:'detached'});
        central=await start('server');
        await page.evaluate(()=>window.dispatchEvent(new Event('online')));
        await page.locator('#device-status').waitFor({state:'hidden'});
        await page.locator('.equipment-record-link').filter({hasText:'Provisional'}).waitFor({state:'detached'});
        await page.locator('.equipment-record-link').first().click();
        await page.locator('textarea').first().waitFor();
        await page.locator('button[type=submit].button').filter({hasText:'Guardar'}).click();
        await page.locator('[data-recovery-form]').waitFor({state:'detached'});
        await page.locator('#workspace-notice').filter({hasText:'Cambios guardados.'}).waitFor();
        await page.evaluate(()=>window.kardexSync());
        await page.goto(device+'/intervenciones/1');
        assert.equal(await page.locator('textarea').first().inputValue(),'Sin perder la pantalla');
        await new Promise(resolve=>{central.once('exit',resolve);central.kill();});
        await page.evaluate(()=>window.kardexSync());
        await page.locator('#device-status').filter({hasText:'Sin conexión'}).waitFor();
        await page.locator('.compact-activity select').first().selectOption('realizado');
        await page.locator('.activity-details-toggle').first().click();
        const fileInput=page.locator('input[aria-label="Elegir fotos de archivos"]').first();
        assert.equal(await fileInput.evaluate(el=>getComputedStyle(el).opacity),'0');
        const evidence=run('device',['-r','ob_start();imagejpeg(imagecreatetruecolor(24,24));echo base64_encode(ob_get_clean());']);
        const busy = page.locator('.photo-add-button[aria-busy="true"]');
        const spinning = busy.waitFor({timeout:8000});
        await page.locator('input[aria-label="Elegir fotos de archivos"]').first()
            .setInputFiles({name:'evidencia.jpg',mimeType:'image/jpeg',buffer:Buffer.from(evidence,'base64')});
        await spinning;
        await page.locator('.pending-photo img').first().waitFor();
        await busy.waitFor({state:'hidden'});
        await page.locator('.footer-cancel').click();
        await page.locator('[data-keep-editing]').click();
        assert.ok(await page.locator('.pending-photo img').first().isVisible());
        await page.locator('.activity-details-toggle').first().click();
        await page.locator('textarea').nth(1).fill('Funcionando');
        page.on('dialog',async d=>{ errors.push(d.type()); await d.accept(); });
        await page.locator('button[type=submit].button').filter({hasText:'Guardar'}).click();
        await page.waitForURL(device+'/proyectos/1');
        await page.locator('.equipment-record-link').first().click();
        assert.equal(await page.locator('textarea').nth(1).inputValue(),'Funcionando');
        await page.locator('button[title="Enviar a revisión"]').click();
        await page.locator('[data-recovery-form]').waitFor({state:'detached'});
        await page.locator('.equipment-register-item').getByText('Pendiente de envío').waitFor();
        await page.locator('.equipment-record-link').first().click();
        await page.locator('.detail-sheet').getByText('Pendiente de envío').waitFor();
        await page.locator('.detail-sheet a[href$="/imprimir"]').first().click();
        const viewer = page.locator('#pdf-viewer');
        await viewer.locator('canvas[data-ready]').first().waitFor({timeout:15000});
        await viewer.locator('[data-action="plus"]').click();
        assert.equal(await viewer.locator('[data-action="reset"]').innerText(),'125%');
        await viewer.locator('[data-action="close"]').click();
        await page.locator('.detail-sheet').getByText('Pendiente de envío').waitFor();
        const pdf=await page.request.get(device+'/intervenciones/1/imprimir');
        assert.equal(pdf.status(),200);
        assert.equal((await pdf.body()).subarray(0,4).toString(),'%PDF');
        central=await start('server');
        await page.evaluate(()=>window.dispatchEvent(new Event('online')));
        await page.locator('#device-status').waitFor({state:'hidden'});
        await page.locator('.detail-sheet').getByText('En revisión').waitFor();
        await page.goto(device+'/proyectos/1');
        await page.locator('.equipment-record-link').first().click();
        await page.locator('.detail-sheet').getByText('En revisión').waitFor();
        assert.equal(await page.locator('#device-status').innerText(),'');
        await page.goto(device+'/intervenciones/1');
        await page.locator('.detail-sheet').getByText('En revisión').waitFor();
        for(let pass=0;pass<2;pass++){
            await new Promise(resolve=>{central.once('exit',resolve);central.kill();});
            await page.evaluate(()=>window.kardexSync());
            await page.locator('#device-status').filter({hasText:'Sin conexión'}).waitFor();
            await page.reload();
            await page.locator('.detail-sheet').getByText('En revisión').waitFor();
            const thumb=await page.request.get(device+'/fotos/1/miniatura');
            assert.equal(thumb.status(),200);
            assert.equal((await thumb.body()).subarray(0,2).toString('hex'),'ffd8');
            const copy=await page.request.get(device+'/intervenciones/1/imprimir');
            assert.equal(copy.status(),200);
            assert.ok((await copy.body()).includes(Buffer.from('/DCTDecode')));
            central=await start('server');
            await page.evaluate(()=>window.dispatchEvent(new Event('online')));
            await page.locator('#device-status').waitFor({state:'hidden'});
        }
        const result=run('server',['-r',laravel+String.raw`echo json_encode(App\Models\Intervention::get(['number','status','observations','conclusions']));`]);
        assert.deepEqual(JSON.parse(result),[{number:1,status:'revision',observations:'Sin perder la pantalla',conclusions:'Funcionando'}]);
        assert.equal(run('server',['-r',laravel+String.raw`echo App\Models\Photo::count();`]),'1');
        assert.equal(fs.readdirSync(path.join(base,'device','storage','app','private','livewire-tmp')).length,0);
        assert.deepEqual(errors,[]);
        console.log('OK · Inicio, desconexión, recarga, edición, foto, PDF local, envío en cola, reconexión y correlativo definitivo.');
    } catch (error) {
        if(page) console.log(new URL(page.url()).pathname, (await page.locator('body').innerText()).slice(0,1000),errors);
        console.error(error);process.exitCode=1;
    } finally {
        await browser?.close();
        for (const p of processes) if(!p.killed)p.kill();
    }
})();
