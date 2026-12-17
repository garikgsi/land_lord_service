package io.tcu.landlordservice;

import android.content.Context;
import android.content.SharedPreferences;
import android.security.keystore.KeyGenParameterSpec;
import android.security.keystore.KeyProperties;
import android.util.Base64;
import androidx.core.app.NotificationManagerCompat;
import com.getcapacitor.JSObject;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;
import java.nio.charset.StandardCharsets;
import java.security.KeyStore;
import javax.crypto.Cipher;
import javax.crypto.KeyGenerator;
import javax.crypto.SecretKey;
import javax.crypto.spec.GCMParameterSpec;

@CapacitorPlugin(name = "AndroidSession")
public class SessionPlugin extends Plugin {
    private static final String ALIAS = "lls.session";
    private static final String STORE = "AndroidKeyStore";

    private SharedPreferences storage() {
        return getContext().getSharedPreferences(ALIAS, Context.MODE_PRIVATE);
    }

    private SecretKey key() throws Exception {
        KeyStore store = KeyStore.getInstance(STORE);
        store.load(null);
        if (store.containsAlias(ALIAS)) return (SecretKey) store.getKey(ALIAS, null);
        KeyGenerator generator = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, STORE);
        generator.init(new KeyGenParameterSpec.Builder(ALIAS,
            KeyProperties.PURPOSE_ENCRYPT | KeyProperties.PURPOSE_DECRYPT)
            .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
            .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE).build());
        return generator.generateKey();
    }

    @PluginMethod
    public void save(PluginCall call) {
        try {
            Cipher cipher = Cipher.getInstance("AES/GCM/NoPadding");
            cipher.init(Cipher.ENCRYPT_MODE, key());
            byte[] data = cipher.doFinal(call.getString("value").getBytes(StandardCharsets.UTF_8));
            storage().edit().putString("iv", Base64.encodeToString(cipher.getIV(), Base64.NO_WRAP))
                .putString("data", Base64.encodeToString(data, Base64.NO_WRAP)).apply();
            call.resolve();
        } catch (Exception e) {
            storage().edit().clear().apply();
            call.reject("Session encryption failed");
        }
    }

    @PluginMethod
    public void read(PluginCall call) {
        JSObject result = new JSObject();
        try {
            if (storage().contains("data")) {
                Cipher cipher = Cipher.getInstance("AES/GCM/NoPadding");
                byte[] iv = Base64.decode(storage().getString("iv", ""), Base64.NO_WRAP);
                cipher.init(Cipher.DECRYPT_MODE, key(), new GCMParameterSpec(128, iv));
                byte[] data = Base64.decode(storage().getString("data", ""), Base64.NO_WRAP);
                result.put("value", new String(cipher.doFinal(data), StandardCharsets.UTF_8));
            }
        } catch (Exception e) {
            storage().edit().clear().apply();
        }
        call.resolve(result);
    }

    @PluginMethod
    public void clear(PluginCall call) {
        storage().edit().clear().apply();
        call.resolve();
    }

    @PluginMethod
    public void pushStatus(PluginCall call) {
        JSObject status = new JSObject();
        status.put("configured", getContext().getResources()
            .getIdentifier("google_app_id", "string", getContext().getPackageName()) != 0);
        status.put("enabled", NotificationManagerCompat.from(getContext()).areNotificationsEnabled());
        call.resolve(status);
    }
}
