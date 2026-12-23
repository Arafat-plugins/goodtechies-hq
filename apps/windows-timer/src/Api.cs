// Api.cs — the goodERP timer API (docs/extension-api.md), the same one the Chrome extension uses,
// with `client: desktop` on pairing and heartbeats so the server knows which app it is.

using System;
using System.Collections.Generic;
using System.Net;
using System.Net.Http;
using System.Net.Http.Headers;
using System.Text;
using System.Threading.Tasks;

namespace GoodErpTimer
{
    internal sealed class ApiResult
    {
        public int Status;
        public bool Offline;
        public Dictionary<string, object> Data;

        public bool Ok
        {
            get { return Status >= 200 && Status < 300; }
        }
    }

    internal sealed class Api
    {
        public const string Version = "1.4.0";

        private readonly HttpClient http;

        public Api()
        {
            // .NET Framework 4.8 does not offer TLS 1.2 / 1.3 by itself on every Windows build.
            ServicePointManager.SecurityProtocol |= SecurityProtocolType.Tls12 | (SecurityProtocolType)12288;
            http = new HttpClient();
            http.Timeout = TimeSpan.FromSeconds(30);
        }

        public async Task<ApiResult> Send(string server, string token, string method, string path, object body)
        {
            var result = new ApiResult();
            try
            {
                var request = new HttpRequestMessage(new HttpMethod(method), server.TrimEnd('/') + path);
                request.Headers.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
                request.Headers.TryAddWithoutValidation("X-Timer-Client", "desktop/" + Version);
                if (!string.IsNullOrEmpty(token))
                {
                    request.Headers.Authorization = new AuthenticationHeaderValue("Bearer", token);
                }
                if (body != null)
                {
                    request.Content = new StringContent(Json.Write(body), Encoding.UTF8, "application/json");
                }

                using (HttpResponseMessage response = await http.SendAsync(request))
                {
                    result.Status = (int)response.StatusCode;
                    result.Data = Json.Read(await response.Content.ReadAsStringAsync());
                }
            }
            catch (HttpRequestException)
            {
                result.Offline = true;
            }
            catch (TaskCanceledException)
            {
                result.Offline = true;
            }
            catch (WebException)
            {
                result.Offline = true;
            }
            return result;
        }
    }
}
