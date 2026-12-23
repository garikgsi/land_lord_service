package io.tcu.landlordservice;

import android.app.Activity;
import android.os.CancellationSignal;
import androidx.core.content.ContextCompat;
import androidx.credentials.CreateCredentialResponse;
import androidx.credentials.CreatePasswordRequest;
import androidx.credentials.CredentialManager;
import androidx.credentials.CredentialManagerCallback;
import androidx.credentials.GetCredentialRequest;
import androidx.credentials.GetCredentialResponse;
import androidx.credentials.GetPasswordOption;
import androidx.credentials.PasswordCredential;
import androidx.credentials.exceptions.CreateCredentialException;
import androidx.credentials.exceptions.GetCredentialCancellationException;
import androidx.credentials.exceptions.GetCredentialException;
import androidx.credentials.exceptions.NoCredentialException;
import com.getcapacitor.JSObject;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;

@CapacitorPlugin(name = "AndroidPasswords")
public class PasswordsPlugin extends Plugin {
    private final CancellationSignal lifetime = new CancellationSignal();

    @Override
    protected void handleOnDestroy() {
        lifetime.cancel();
    }

    @PluginMethod
    public void pick(PluginCall call) {
        Activity activity = getActivity();
        activity.runOnUiThread(() -> {
            try {
                GetCredentialRequest request = new GetCredentialRequest.Builder()
                    .addCredentialOption(new GetPasswordOption())
                    .build();
                CredentialManager.create(activity).getCredentialAsync(
                    activity, request, lifetime, ContextCompat.getMainExecutor(activity),
                    new CredentialManagerCallback<GetCredentialResponse, GetCredentialException>() {
                        @Override
                        public void onResult(GetCredentialResponse response) {
                            if (!(response.getCredential() instanceof PasswordCredential password)) {
                                call.reject("Password unavailable");
                                return;
                            }
                            JSObject result = new JSObject();
                            result.put("email", password.getId());
                            result.put("password", password.getPassword());
                            call.resolve(result);
                        }

                        @Override
                        public void onError(GetCredentialException error) {
                            if (error instanceof GetCredentialCancellationException) {
                                call.resolve();
                            } else if (error instanceof NoCredentialException) {
                                call.reject("No saved passwords", "EMPTY");
                            } else {
                                call.reject("Password manager unavailable");
                            }
                        }
                    });
            } catch (RuntimeException error) {
                call.reject("Password manager unavailable");
            }
        });
    }

    @PluginMethod
    public void save(PluginCall call) {
        Activity activity = getActivity();
        activity.runOnUiThread(() -> {
            try {
                CreatePasswordRequest request = new CreatePasswordRequest(
                    call.getString("email"), call.getString("password"));
                CredentialManager.create(activity).createCredentialAsync(
                    activity, request, lifetime, ContextCompat.getMainExecutor(activity),
                    new CredentialManagerCallback<CreateCredentialResponse, CreateCredentialException>() {
                        @Override
                        public void onResult(CreateCredentialResponse response) {
                            call.resolve();
                        }

                        @Override
                        public void onError(CreateCredentialException error) {
                            // Declining to save must not undo an authenticated session.
                            call.resolve();
                        }
                    });
            } catch (RuntimeException error) {
                call.resolve();
            }
        });
    }
}
